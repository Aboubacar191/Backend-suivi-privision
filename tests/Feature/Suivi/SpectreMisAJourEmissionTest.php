<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Modules\Core\Events\SpectreMisAJour;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\FonctionDecisionnelle;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\EnregistrementActivite;
use Modules\Core\Services\ServiceParticipantActivite;
use Modules\Suivi\Services\SpectrePiste;
use Tests\TestCase;

/**
 * ARCHI-L3 § ADR-L3-01 — SpectreMisAJour, SEUL evenement emis par suivi.
 * DEUX declencheurs (PUT du spectre d'une piste, ActiviteEnregistree),
 * DEUX cas de non-emission (couverture indefinie, activite sans piste).
 */
class SpectreMisAJourEmissionTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Piste $piste;

    private FonctionDecisionnelle $fonction;

    private Contact $contact;

    private Utilisateur $auteur;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $porteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $porteur->getKey(),
        ]);
        $this->fonction = FonctionDecisionnelle::factory()->for($this->filiale, 'filiale')->create();
        $this->contact = Contact::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'fonction_decisionnelle_id' => $this->fonction->getKey(),
        ]);
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    /**
     * DECLENCHEUR 1 — PUT du spectre d'une piste : UN evenement, couverture
     * en chaine a 4 decimales, apres commit.
     */
    public function test_le_remplacement_du_spectre_emet_spectremisajour(): void
    {
        Event::fake([SpectreMisAJour::class]);

        app(SpectrePiste::class)->remplacer($this->piste, [
            ['fonction_decisionnelle_id' => $this->fonction->getKey(), 'contact_id' => $this->contact->getKey(), 'poids' => 4],
        ], $this->auteur);

        Event::assertDispatched(SpectreMisAJour::class, function (SpectreMisAJour $e): bool {
            $this->assertSame($this->piste->getKey(), $e->pisteId);
            $this->assertSame($this->filiale->getKey(), $e->filialeId);
            $this->assertMatchesRegularExpression('/^\d\.\d{4}$/', $e->couverture, 'La couverture voyage en chaine a 4 decimales.');

            return true;
        });
    }

    /**
     * NON-EMISSION 1 — couverture indefinie (spectre reste vide) : AUCUN
     * evenement.
     */
    public function test_remplacer_par_un_spectre_vide_nemet_aucun_evenement(): void
    {
        Event::fake([SpectreMisAJour::class]);

        app(SpectrePiste::class)->remplacer($this->piste, [], $this->auteur);

        Event::assertNotDispatched(SpectreMisAJour::class);
    }

    /**
     * DECLENCHEUR 2 — ActiviteEnregistree sur une piste a spectre NON vide :
     * UN evenement, sans que suivi soit appele explicitement (c'est le cas
     * qu'aucune lecture de docs/api.md ne laisse deviner, ADR-L3-01).
     */
    public function test_enregistrer_une_activite_sur_une_piste_a_spectre_emet_spectremisajour(): void
    {
        app(SpectrePiste::class)->remplacer($this->piste, [
            ['fonction_decisionnelle_id' => $this->fonction->getKey(), 'contact_id' => $this->contact->getKey(), 'poids' => 4],
        ], $this->auteur);

        // Event::fake() intercepterait aussi la resolution des LISTENERS en
        // file (ShouldQueue) attaches a ActiviteEnregistree, qui n'est pas
        // l'evenement sous fake : on espionne donc SpectreMisAJour par un
        // second ecouteur reel plutot que par Event::fake(), pour ne pas
        // interferer avec le declencheur reellement sous test.
        $recus = [];
        Event::listen(SpectreMisAJour::class, function (SpectreMisAJour $e) use (&$recus): void {
            $recus[] = $e;
        });

        $type = TypeActivite::factory()->for($this->filiale, 'filiale')->create();
        $activite = app(EnregistrementActivite::class)->enregistrer([
            'piste_id' => $this->piste->getKey(),
            'tiers_id' => $this->piste->tiers_id,
            'type_activite_id' => $type->getKey(),
            'date_heure' => now()->subHour(),
            'objet' => 'RDV decisionnel',
        ], $this->filiale->getKey(), $this->auteur);

        app(ServiceParticipantActivite::class)->definir($activite, [
            ['contact_id' => $this->contact->getKey()],
        ], $this->auteur);

        // Le SECOND declencheur (ADR-L3-01) reagit a ActiviteEnregistree :
        // il emet DES QUE l'activite est enregistree sur une piste a
        // spectre non vide, sans attendre ni verifier la venue ulterieure
        // de participants — c'est ce qui rend le declencheur independant de
        // suivi. La valeur transportee (definie, meme a 0) suffit a
        // prouver l'emission ; sa justesse est couverte par
        // CouvertureDecisionnelleTest.
        $this->assertNotEmpty($recus, 'SpectreMisAJour doit etre emis par le second declencheur (ActiviteEnregistree).');
        $this->assertSame($this->piste->getKey(), $recus[0]->pisteId);
    }

    /**
     * NON-EMISSION 2 — l'activite n'a PAS de piste (piste_id nullable,
     * prospection amont) : le listener sort sans rien faire.
     */
    public function test_activite_sans_piste_nemet_aucun_evenement(): void
    {
        app(SpectrePiste::class)->remplacer($this->piste, [
            ['fonction_decisionnelle_id' => $this->fonction->getKey(), 'contact_id' => $this->contact->getKey(), 'poids' => 4],
        ], $this->auteur);

        Event::fake([SpectreMisAJour::class]);

        $type = TypeActivite::factory()->for($this->filiale, 'filiale')->create();
        app(EnregistrementActivite::class)->enregistrer([
            'tiers_id' => $this->piste->tiers_id,
            'type_activite_id' => $type->getKey(),
            'date_heure' => now()->subHour(),
            'objet' => 'Prospection amont, sans piste',
        ], $this->filiale->getKey(), $this->auteur);

        Event::assertNotDispatched(SpectreMisAJour::class);
    }
}
