<?php

namespace Tests\Feature\Core\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Modules\Core\Events\DevisAccepte;
use Modules\Core\Events\DevisEmis;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\EmissionDevis;
use Modules\Core\Services\ReponseDevis;
use Tests\TestCase;

/**
 * ARCHI-L2 § ADR-L2-05, ADR-L2-01 — RG-13. CA-35.
 */
class EmissionReponseDevisTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Utilisateur $auteur;

    private Piste $piste;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        // en_cours : seul statut de piste ou l'emission d'un devis peut
        // encore la faire progresser vers offre_emise (RG-13).
        $this->piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'statut' => 'en_cours']);
    }

    /**
     * CA-35 — « un devis... quand il passe a emis... alors la piste passe
     * a offre_emise et l'evenement DevisEmis est publie avec sa charge
     * utile complete ».
     */
    public function test_emettre_fait_passer_la_piste_a_offre_emise_et_publie_devisemis(): void
    {
        Event::fake([DevisEmis::class]);

        $devis = Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'statut' => 'brouillon',
            'total_ht' => 1_500_000,
            'devise' => 'XOF',
        ]);

        app(EmissionDevis::class)->emettre($devis, $this->auteur);

        $this->piste->refresh();
        $this->assertSame('offre_emise', $this->piste->statut);

        $devis->refresh();
        $this->assertSame('emis', $devis->statut);
        $this->assertNotNull($devis->date_emission);

        Event::assertDispatched(DevisEmis::class, function (DevisEmis $e) use ($devis): bool {
            $this->assertSame($devis->getKey(), $e->devisId);
            $this->assertSame($this->filiale->getKey(), $e->filialeId);
            $this->assertSame($this->piste->getKey(), $e->pisteId);
            $this->assertSame(1_500_000, $e->montantHt);
            $this->assertSame('XOF', $e->devise);
            $this->assertSame($this->auteur->getKey(), $e->declencheurUtilisateurId);
            $this->assertNotSame('', $e->emisLe, 'emisLe doit porter une date ISO 8601, jamais une chaine vide.');

            return true;
        });
    }

    public function test_emettre_un_devis_deja_emis_est_refuse(): void
    {
        $devis = Devis::factory()->emis()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $this->piste->getKey()]);

        try {
            app(EmissionDevis::class)->emettre($devis, $this->auteur);
            $this->fail('ConflitDonnees attendue.');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('transition_statut_interdite', $exception->codeMetier);
        }
    }

    /**
     * RG-13 — si la piste est deja au-dela d'offre_emise (negociation), on
     * ne la fait PAS regresser : la transition de piste est simplement
     * omise, l'emission du devis reussit quand meme.
     */
    public function test_emettre_ne_fait_pas_regresser_une_piste_deja_en_negociation(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'statut' => 'negociation']);
        $devis = Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $piste->getKey(), 'statut' => 'brouillon']);

        app(EmissionDevis::class)->emettre($devis, $this->auteur);

        $piste->refresh();
        $this->assertSame('negociation', $piste->statut, 'La piste ne doit jamais regresser.');
    }

    public function test_repondre_accepte_publie_devisaccepte_avec_la_date_saisie(): void
    {
        Event::fake([DevisAccepte::class]);

        $devis = Devis::factory()->emis()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'total_ht' => 2_000_000,
        ]);

        app(ReponseDevis::class)->repondre($devis, 'accepte', $this->auteur, '2026-03-15');

        $devis->refresh();
        $this->assertSame('accepte', $devis->statut);
        $this->assertSame('2026-03-15', $devis->date_acceptation->toDateString());

        Event::assertDispatched(DevisAccepte::class, fn (DevisAccepte $e): bool => $e->devisId === $devis->getKey()
            && $e->accepteLe === '2026-03-15'
            && $e->montantHt === 2_000_000);
    }

    public function test_repondre_refuse_necrit_aucun_evenement(): void
    {
        Event::fake([DevisAccepte::class]);

        $devis = Devis::factory()->emis()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $this->piste->getKey()]);

        app(ReponseDevis::class)->repondre($devis, 'refuse', $this->auteur);

        $devis->refresh();
        $this->assertSame('refuse', $devis->statut);

        Event::assertNotDispatched(DevisAccepte::class);
    }

    public function test_repondre_a_un_devis_non_emis_est_refuse(): void
    {
        $devis = Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $this->piste->getKey(), 'statut' => 'brouillon']);

        $this->expectException(ConflitDonnees::class);

        app(ReponseDevis::class)->repondre($devis, 'accepte', $this->auteur);
    }

    public function test_repondre_avec_une_valeur_invalide_est_refuse(): void
    {
        $devis = Devis::factory()->emis()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $this->piste->getKey()]);

        try {
            app(ReponseDevis::class)->repondre($devis, 'en_attente', $this->auteur);
            $this->fail('DonneeInvalideMetier attendue.');
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('reponse_devis_invalide', $exception->codeMetier);
        }
    }
}
