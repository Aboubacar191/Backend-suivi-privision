<?php

namespace Tests\Feature\Pilotage\Jobs;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\ActivationModule;
use Modules\Core\Services\ResolutionDestinataires;
use Modules\Pilotage\Jobs\CalculerSuiviPeriode;
use Modules\Pilotage\Models\HypotheseLigne;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Services\SuiviDePeriode;
use Tests\Support\CreeLesRoles;
use Tests\Support\EmetteurNotificationEnregistreur;
use Tests\TestCase;

/**
 * ARCHI-L7 § ADR-L7-01, ADR-L7-02, ADR-L7-08, notifications.ce_qui_la_remplit
 * point (C) (L7b) — EF-P7.7 : le passage en Vigilance EMET
 * 'statut_periode_degrade', BRANCHE SUR LE POINT D'ACCROCHE EXISTANT de
 * Modules\Pilotage\Jobs\CalculerSuiviPeriode (ADR-L6-06), aucun second
 * mecanisme de detection.
 *
 * MEME TRAITEMENT DE L'OBSTACLE DB::afterCommit QUE Tests\Feature\Suivi\
 * Services\CircuitValidationDevisNotificationTest : Core\Contracts\
 * EmetteurNotification est substitue par Tests\Support\
 * EmetteurNotificationEnregistreur, qui capture la DemandeNotification sans
 * rien persister — la persistance reelle est prouvee independamment par
 * EmissionNotificationTest.
 */
class CalculerSuiviPeriodeNotificationTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private EmetteurNotificationEnregistreur $enregistreur;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
        $this->enregistreur = new EmetteurNotificationEnregistreur;

        Carbon::setTestNow(Carbon::parse('2026-03-15'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function activerPilotage(Filiale $filiale): void
    {
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'pilotage', 'actif' => true]);
    }

    /**
     * PERIODE LIMITEE AU SEUL MOIS COURANT (2026-03) : un seul mois a
     * ecrire par appel, pour ne pas melanger dans le meme test le
     * rattrapage des mois passes absents (ADR-L6-03) et « le passage en
     * Vigilance » que ce test verifie. AUCUNE pilotage.entree_pipeline,
     * AUCUN pilotage.cascade_calculee : pipeline_brut = pipeline_pondere =
     * pipelineRequisTotal = 0. Avec l'objectif_ca par defaut de la
     * fabrique (400 000 000, jamais nul), Modules\Pilotage\Services\
     * EvaluateurStatut rend 'vigilance' des la PREMIERE evaluation
     * (caRestant > 0, pipeline_pondere(0) < caRestant ; pipelineRequisRestant
     * = 0, pipeline_brut(0) >= 0).
     */
    private function creerJeuEnVigilance(Filiale $filiale, ?int $objectifCa = null): JeuHypotheses
    {
        $jeu = JeuHypotheses::factory()->create(array_filter([
            'filiale_id' => $filiale->getKey(),
            'date_debut' => '2026-03-01',
            'date_fin' => '2026-03-31',
            'objectif_ca' => $objectifCa,
        ], static fn ($valeur): bool => $valeur !== null));

        $ligneOffre = LigneOffre::query()->create(['filiale_id' => $filiale->getKey(), 'libelle' => 'Etudes']);
        HypotheseLigne::query()->create([
            'filiale_id' => $filiale->getKey(),
            'jeu_id' => $jeu->getKey(),
            'ligne_offre_id' => $ligneOffre->getKey(),
            'part' => '1.0000',
            'ticket_moyen' => 10_000_000,
        ]);

        $valideur = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $jeu->update(['statut' => 'actif', 'valide_par' => $valideur->getKey(), 'valide_at' => Carbon::now()]);

        return $jeu->refresh();
    }

    private function executerJob(CalculerSuiviPeriode $job): void
    {
        $job->handle(
            app(ActivationModule::class),
            app(SuiviDePeriode::class),
            $this->enregistreur,
            new ResolutionDestinataires,
        );
    }

    public function test_le_passage_en_vigilance_emet_statut_periode_degrade_vers_rc_et_dg(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $this->activerPilotage($filiale);
        $jeu = $this->creerJeuEnVigilance($filiale);

        $rc = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $rc->assignRole('responsable_commercial');
        $dg = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $dg->assignRole('dg_filiale');
        $commercial = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $commercial->assignRole('commercial');

        $this->executerJob(new CalculerSuiviPeriode($filiale->getKey(), $jeu->getKey()));

        $emises = $this->enregistreur->recuesDeType('statut_periode_degrade');
        $this->assertCount(1, $emises, 'Une seule ligne mensuelle est ecrite lors du premier calcul (le mois courant).');

        $demande = $emises[0];
        $this->assertSame($filiale->getKey(), $demande->filialeId);
        $this->assertEqualsCanonicalizing([$rc->getKey(), $dg->getKey()], $demande->destinataires);
        $this->assertNotContains($commercial->getKey(), $demande->destinataires);
    }

    /**
     * ADR-L7-01 -- objet_type et objet_id restent NULS ensemble (CHECK de
     * table) : pilotage.suivi_periode est cle par (jeu_id, mois), pas par
     * un identifiant unitaire porte par ce job.
     */
    public function test_lobjet_declencheur_reste_opaque_et_nul(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $this->activerPilotage($filiale);
        $jeu = $this->creerJeuEnVigilance($filiale);

        $this->executerJob(new CalculerSuiviPeriode($filiale->getKey(), $jeu->getKey()));

        $demande = $this->enregistreur->recuesDeType('statut_periode_degrade')[0];
        $this->assertNull($demande->objetType);
        $this->assertNull($demande->objetId);
    }

    /**
     * Le mois courant est TOUJOURS reecrit (ADR-L6-03) : un second appel le
     * meme jour recalcule le MEME statut 'vigilance' -- ancien_statut vaut
     * desormais 'vigilance' lui-meme, donc CE N'EST PLUS UNE ENTREE en
     * vigilance : aucune seconde emission.
     */
    public function test_rester_en_vigilance_ne_reemet_pas(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $this->activerPilotage($filiale);
        $jeu = $this->creerJeuEnVigilance($filiale);

        $this->executerJob(new CalculerSuiviPeriode($filiale->getKey(), $jeu->getKey()));
        $this->executerJob(new CalculerSuiviPeriode($filiale->getKey(), $jeu->getKey()));

        $this->assertCount(1, $this->enregistreur->recuesDeType('statut_periode_degrade'));
    }

    /**
     * chk_jeu_hypotheses_objectif_ca INTERDIT objectif_ca = 0 (CHECK
     * objectif_ca > 0) : le 'securise' est donc obtenu par un CA SIGNE qui
     * couvre l'objectif (caRestant <= 0), pas par un objectif nul. Un devis
     * ACCEPTE du mois courant, total_ht >= objectif_ca (fabrique :
     * 400 000 000), rend caSigneCumule >= objectif_ca -> caRestant <= 0 ->
     * pipeline_pondere(0) >= caRestant -> 'securise' des la premiere
     * evaluation : jamais 'vigilance', jamais d'emission.
     */
    public function test_rester_securise_nemet_rien(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $this->activerPilotage($filiale);
        $jeu = $this->creerJeuEnVigilance($filiale);

        $tiers = Tiers::factory()->create(['filiale_id' => $filiale->getKey()]);
        $commercial = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $commercial->getKey(),
            'statut' => 'gagnee',
        ]);
        Devis::factory()->create([
            'filiale_id' => $filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'statut' => 'accepte',
            'date_emission' => '2026-03-01',
            'date_acceptation' => '2026-03-05',
            'total_ht' => 500_000_000,
            'total_recurrent_mensuel_ht' => 0,
        ]);

        $this->executerJob(new CalculerSuiviPeriode($filiale->getKey(), $jeu->getKey()));

        $this->assertSame([], $this->enregistreur->recuesDeType('statut_periode_degrade'));
    }
}
