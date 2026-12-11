<?php

namespace Tests\Feature\Core\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Modules\Core\Events\PisteAbandonnee;
use Modules\Core\Events\PistePerdue;
use Modules\Core\Events\PisteQualifiee;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\HistoriqueStatutPiste;
use Modules\Core\Models\MotifPerte;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\TransitionStatutPiste;
use Tests\TestCase;

/**
 * ARCHI-L2 § modele_donnees « core_piste », ADR-L2-01 — RG-13, RG-16.
 */
class TransitionStatutPisteTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Utilisateur $auteur;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    public function test_qualifier_passe_de_qualification_a_en_cours_et_publie_pistequalifiee(): void
    {
        Event::fake([PisteQualifiee::class]);

        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'statut' => 'qualification']);

        app(TransitionStatutPiste::class)->qualifier($piste, $this->auteur);

        $piste->refresh();
        $this->assertSame('en_cours', $piste->statut);

        Event::assertDispatched(PisteQualifiee::class, fn (PisteQualifiee $e): bool => $e->pisteId === $piste->getKey()
            && $e->filialeId === $this->filiale->getKey()
            && $e->tiersId === $piste->tiers_id
            && $e->declencheurUtilisateurId === $this->auteur->getKey());

        $this->assertSame(1, HistoriqueStatutPiste::query()->where('piste_id', $piste->getKey())->count());
    }

    public function test_une_transition_interdite_est_refusee_en_409(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'statut' => 'gagnee']);

        try {
            app(TransitionStatutPiste::class)->qualifier($piste, $this->auteur);
            $this->fail('ConflitDonnees attendue.');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('transition_statut_interdite', $exception->codeMetier);
        }
    }

    /**
     * RG-16 — perdue et abandonnee exigent un motif. La signature de
     * marquerPerdue()/marquerAbandonnee() (int $motifId, NON nullable) rend
     * deja IMPOSSIBLE d'appeler ces methodes sans motif — garantie plus
     * forte qu'un controle a l'execution. Le controle DonneeInvalideMetier
     * de transiter() reste un filet DEFENSIF pour tout futur appelant
     * interne qui passerait null (verrouille directement ici, sans
     * detourner le typage des methodes publiques).
     */
    public function test_transiter_refuse_perdue_sans_motif_si_appele_sans_le_typage_public(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'statut' => 'en_cours']);
        $service = app(TransitionStatutPiste::class);

        $methode = new \ReflectionMethod($service, 'transiter');
        $methode->setAccessible(true);

        try {
            $methode->invoke($service, $piste, 'perdue', $this->auteur, null, null);
            $this->fail('DonneeInvalideMetier attendue.');
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('motif_requis', $exception->codeMetier);
        }

        $piste->refresh();
        $this->assertSame('en_cours', $piste->statut, 'La piste ne doit PAS avoir change de statut : le refus precede toute ecriture.');
    }

    public function test_marquer_perdue_avec_motif_publie_pisteperdue(): void
    {
        Event::fake([PistePerdue::class]);

        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'statut' => 'en_cours']);
        $motif = MotifPerte::factory()->for($this->filiale, 'filiale')->create();

        app(TransitionStatutPiste::class)->marquerPerdue($piste, $motif->getKey(), $this->auteur);

        $piste->refresh();
        $this->assertSame('perdue', $piste->statut);
        $this->assertSame($motif->getKey(), $piste->motif_id);

        Event::assertDispatched(PistePerdue::class, fn (PistePerdue $e): bool => $e->pisteId === $piste->getKey() && $e->motifId === $motif->getKey());
    }

    public function test_marquer_abandonnee_avec_motif_publie_pisteabandonnee(): void
    {
        Event::fake([PisteAbandonnee::class]);

        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'statut' => 'en_cours']);
        $motif = MotifPerte::factory()->for($this->filiale, 'filiale')->create();

        app(TransitionStatutPiste::class)->marquerAbandonnee($piste, $motif->getKey(), $this->auteur);

        $piste->refresh();
        $this->assertSame('abandonnee', $piste->statut);

        Event::assertDispatched(PisteAbandonnee::class);
    }

    /**
     * RG-16 — gagnee exige un devis ACCEPTE.
     */
    public function test_marquer_gagnee_sans_devis_accepte_est_refuse(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'statut' => 'negociation']);

        try {
            app(TransitionStatutPiste::class)->marquerGagnee($piste, $this->auteur);
            $this->fail('ConflitDonnees attendue.');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('transition_statut_interdite', $exception->codeMetier);
        }
    }

    public function test_marquer_gagnee_avec_devis_accepte_reussit(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'statut' => 'negociation']);
        Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $piste->getKey(), 'statut' => 'accepte']);

        app(TransitionStatutPiste::class)->marquerGagnee($piste, $this->auteur);

        $piste->refresh();
        $this->assertSame('gagnee', $piste->statut);
    }

    /**
     * RG-26, EF-4.6, second volet — une piste gagnee REACTIVE son tiers s'il
     * est Ancien client.
     */
    public function test_marquer_gagnee_reactive_un_tiers_ancien_client_en_client(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'statut' => 'ancien_client']);
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $tiers->getKey(), 'statut' => 'negociation']);
        Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $piste->getKey(), 'statut' => 'accepte']);

        app(TransitionStatutPiste::class)->marquerGagnee($piste, $this->auteur);

        $this->assertSame('client', $tiers->refresh()->statut);
        $this->assertDatabaseHas('core_historique_statut_tiers', [
            'tiers_id' => $tiers->getKey(),
            'ancien_statut' => 'ancien_client',
            'nouveau_statut' => 'client',
            'valide_par' => $this->auteur->getKey(),
        ]);
    }

    /**
     * Cas normal (immense majorite des pistes gagnees) : aucune ligne
     * d'historique tiers n'est ecrite si le tiers n'est pas Ancien client.
     */
    public function test_marquer_gagnee_ne_touche_pas_un_tiers_qui_nest_pas_ancien_client(): void
    {
        $tiers = Tiers::factory()->client()->create(['filiale_id' => $this->filiale->getKey()]);
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $tiers->getKey(), 'statut' => 'negociation']);
        Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $piste->getKey(), 'statut' => 'accepte']);

        app(TransitionStatutPiste::class)->marquerGagnee($piste, $this->auteur);

        $this->assertSame('client', $tiers->refresh()->statut);
        $this->assertDatabaseMissing('core_historique_statut_tiers', ['tiers_id' => $tiers->getKey()]);
    }

    public function test_lhistorique_est_ecrit_dans_la_meme_transaction_que_le_statut(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'statut' => 'qualification']);

        app(TransitionStatutPiste::class)->qualifier($piste, $this->auteur);

        $historique = HistoriqueStatutPiste::query()->where('piste_id', $piste->getKey())->first();

        $this->assertNotNull($historique);
        $this->assertSame('qualification', $historique->ancien_statut);
        $this->assertSame('en_cours', $historique->nouveau_statut);
        $this->assertSame($this->auteur->getKey(), $historique->auteur_id);
    }
}
