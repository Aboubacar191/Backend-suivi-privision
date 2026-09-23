<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\HistoriqueStatutPiste;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\EtapeBareme;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Models\SuiviPeriode;
use Modules\Pilotage\Services\CaSigne;
use Modules\Pilotage\Services\EvaluateurStatut;
use Modules\Pilotage\Services\SuiviDePeriode;
use Modules\Pilotage\Services\VuePipeline;
use Tests\TestCase;

/**
 * EF-P7.3 a EF-P7.6, ADR-L6-03, ADR-L6-07 — SEUL ECRIVAIN de
 * pilotage.suivi_periode. ET-P03 : le nombre de requetes doit etre IDENTIQUE
 * a 10 pistes et a 500 pistes — c'est cette egalite qui prouve l'absence de
 * N+1, pas le plafond.
 */
class SuiviDePeriodeTest extends TestCase
{
    use RefreshDatabase;

    private SuiviDePeriode $service;

    private Filiale $filiale;

    private Utilisateur $commercial;

    private Tiers $tiers;

    private LigneOffre $ligneOffre;

    private BaremeEntree $bareme;

    private EtapeBareme $etape;

    protected function setUp(): void
    {
        parent::setUp();

        $caSigne = app(CaSigne::class);
        $vuePipeline = app(VuePipeline::class);
        $this->service = new SuiviDePeriode($caSigne, $vuePipeline, new EvaluateurStatut);

        Carbon::setTestNow(Carbon::parse('2026-03-15'));

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $this->ligneOffre = LigneOffre::query()->create(['filiale_id' => $this->filiale->getKey(), 'libelle' => 'Etudes']);

        $this->bareme = BaremeEntree::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'auteur_id' => $this->commercial->getKey(),
            'version' => 1,
            'date_effet' => '2026-01-01',
            'statut' => 'actif',
        ]);

        $this->etape = EtapeBareme::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'bareme_id' => $this->bareme->getKey(),
            'rang' => 1,
            'libelle' => 'Qualification',
            'proba_avec_concurrence' => '0.0500',
            'proba_sans_concurrence' => '0.0500',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function creerJeu(): JeuHypotheses
    {
        return JeuHypotheses::factory()->actif()->create([
            'filiale_id' => $this->filiale->getKey(),
            'date_debut' => '2026-01-01',
            'date_fin' => '2026-06-30',
            'objectif_ca' => 1_000_000_000,
        ]);
    }

    private function creerPisteAuPipeline(string $statut = 'en_cours'): Piste
    {
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'porteur_id' => $this->commercial->getKey(),
            'statut' => $statut,
        ]);

        EntreePipeline::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'ligne_offre_id' => $this->ligneOffre->getKey(),
            'date_entree' => '2026-01-15',
            'bareme_id' => $this->bareme->getKey(),
            'etape_bareme_id' => $this->etape->getKey(),
            'concurrence_a_entree' => 'non',
            'probabilite_base' => '0.0500',
            'plafond' => '0.9000',
            'auteur_id' => $this->commercial->getKey(),
            'montant_estime' => 1_000_000,
        ]);

        return $piste;
    }

    public function test_ecrit_le_mois_courant_avec_les_sept_grandeurs(): void
    {
        $jeu = $this->creerJeu();
        $this->creerPisteAuPipeline();

        Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->creerPisteAuPipeline('gagnee')->getKey(),
            'statut' => 'accepte',
            'date_emission' => '2026-03-01',
            'date_acceptation' => '2026-03-10',
            'total_ht' => 5_000_000,
            'total_recurrent_mensuel_ht' => 0,
        ]);

        $transitions = $this->service->calculer($jeu);

        $ligne = SuiviPeriode::query()->where('jeu_id', $jeu->getKey())->where('mois', '2026-03-01')->first();

        $this->assertNotNull($ligne);
        $this->assertSame(5_000_000, $ligne->ca_signe);
        $this->assertSame(1, $ligne->affaires);
        // Une seule des deux pistes porte un devis (emis en mars) : offres_emises = 1.
        $this->assertSame(1, $ligne->offres_emises);
        // Janvier et fevrier n'avaient aucune ligne : ils sont BACKFILLES en
        // instantanes tardifs (ADR-L6-07), en plus du mois courant.
        $this->assertCount(3, $transitions);
        $moisTraites = array_column($transitions, 'mois');
        $this->assertContains('2026-03-01', $moisTraites);
    }

    public function test_un_second_calcul_le_meme_jour_ne_cree_pas_de_doublon(): void
    {
        $jeu = $this->creerJeu();
        $this->creerPisteAuPipeline();

        $this->service->calculer($jeu);
        $this->service->calculer($jeu);

        $this->assertSame(1, SuiviPeriode::query()->where('jeu_id', $jeu->getKey())->where('mois', '2026-03-01')->count());
    }

    public function test_un_mois_passe_existant_nest_jamais_reecrit(): void
    {
        $jeu = $this->creerJeu();
        $this->creerPisteAuPipeline();

        SuiviPeriode::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'jeu_id' => $jeu->getKey(),
            'mois' => '2026-01-01',
            'ca_signe' => 999,
            'affaires' => 1,
            'offres_emises' => 1,
            'rdv_effectues' => 1,
            'pistes_qualifiees' => 1,
            'pipeline_brut' => 1,
            'pipeline_pondere' => 1,
            'statut' => 'risque',
            'calcule_at' => Carbon::parse('2026-01-31'),
        ]);

        $this->service->calculer($jeu);

        $ligneJanvier = SuiviPeriode::query()->where('jeu_id', $jeu->getKey())->where('mois', '2026-01-01')->first();

        $this->assertSame(999, $ligneJanvier->ca_signe);
        $this->assertSame('risque', $ligneJanvier->statut);
    }

    public function test_un_mois_passe_sans_ligne_est_ecrit_une_fois(): void
    {
        $jeu = $this->creerJeu();
        $this->creerPisteAuPipeline();

        $this->service->calculer($jeu);

        // fevrier n'avait aucune ligne : il doit avoir ete ecrit (instantane tardif).
        $this->assertNotNull(SuiviPeriode::query()->where('jeu_id', $jeu->getKey())->where('mois', '2026-02-01')->first());
    }

    public function test_les_mois_futurs_de_la_periode_ne_sont_jamais_ecrits(): void
    {
        $jeu = $this->creerJeu();
        $this->creerPisteAuPipeline();

        $this->service->calculer($jeu);

        $this->assertNull(SuiviPeriode::query()->where('jeu_id', $jeu->getKey())->where('mois', '2026-06-01')->first());
    }

    public function test_une_periode_entierement_future_necrit_aucune_ligne(): void
    {
        $jeu = JeuHypotheses::factory()->actif()->create([
            'filiale_id' => $this->filiale->getKey(),
            'date_debut' => '2026-07-01',
            'date_fin' => '2026-09-30',
        ]);

        $transitions = $this->service->calculer($jeu);

        $this->assertSame([], $transitions);
        $this->assertSame(0, SuiviPeriode::query()->where('jeu_id', $jeu->getKey())->count());
    }

    /**
     * RG-P12 — un rendez-vous QUALIFIE (type compte_rdv, posterieur a
     * l'emission du premier devis de sa piste) est compte dans
     * rdv_effectues du mois de l'activite.
     */
    public function test_compte_un_rendez_vous_qualifie_dans_rdv_effectues(): void
    {
        $jeu = $this->creerJeu();
        $piste = $this->creerPisteAuPipeline();

        Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'statut' => 'emis',
            'date_emission' => '2026-03-01',
            'date_acceptation' => null,
        ]);

        $typeRdv = TypeActivite::factory()->for($this->filiale, 'filiale')->create(['compte_rdv' => true]);

        Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'type_activite_id' => $typeRdv->getKey(),
            'auteur_id' => $this->commercial->getKey(),
            'date_heure' => '2026-03-10 10:00:00',
        ]);

        $this->service->calculer($jeu);

        $ligne = SuiviPeriode::query()->where('jeu_id', $jeu->getKey())->where('mois', '2026-03-01')->first();

        $this->assertSame(1, $ligne->rdv_effectues);
    }

    /**
     * RG-P12 — une activite ANTERIEURE a l'emission du premier devis
     * n'est PAS un rendez-vous qualifie.
     */
    public function test_ne_compte_pas_une_activite_anterieure_a_lemission_du_devis(): void
    {
        $jeu = $this->creerJeu();
        $piste = $this->creerPisteAuPipeline();

        Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'statut' => 'emis',
            'date_emission' => '2026-03-15',
            'date_acceptation' => null,
        ]);

        $typeRdv = TypeActivite::factory()->for($this->filiale, 'filiale')->create(['compte_rdv' => true]);

        Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'type_activite_id' => $typeRdv->getKey(),
            'auteur_id' => $this->commercial->getKey(),
            'date_heure' => '2026-03-10 10:00:00',
        ]);

        $this->service->calculer($jeu);

        $ligne = SuiviPeriode::query()->where('jeu_id', $jeu->getKey())->where('mois', '2026-03-01')->first();

        $this->assertSame(0, $ligne->rdv_effectues);
    }

    /**
     * RG-P03 — pistes_qualifiees = nombre de lignes de
     * core.historique_statut_piste portant nouveau_statut = 'en_cours' dans
     * le mois, JAMAIS le nombre d'entrees au pipeline.
     */
    public function test_compte_les_pistes_qualifiees_via_lhistorique_de_statut(): void
    {
        $jeu = $this->creerJeu();
        $piste = $this->creerPisteAuPipeline();

        HistoriqueStatutPiste::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'ancien_statut' => 'qualification',
            'nouveau_statut' => 'en_cours',
            'date' => '2026-03-05',
            'auteur_id' => $this->commercial->getKey(),
        ]);

        $this->service->calculer($jeu);

        $ligne = SuiviPeriode::query()->where('jeu_id', $jeu->getKey())->where('mois', '2026-03-01')->first();

        $this->assertSame(1, $ligne->pistes_qualifiees);
    }

    public function test_le_pipeline_pondere_ne_depasse_jamais_le_pipeline_brut(): void
    {
        $jeu = $this->creerJeu();
        $this->creerPisteAuPipeline();

        $this->service->calculer($jeu);

        $ligne = SuiviPeriode::query()->where('jeu_id', $jeu->getKey())->where('mois', '2026-03-01')->first();

        $this->assertLessThanOrEqual($ligne->pipeline_brut, $ligne->pipeline_pondere);
    }

    public function test_le_statut_ecrit_est_lune_des_trois_valeurs_de_rg_p17(): void
    {
        $jeu = $this->creerJeu();
        $this->creerPisteAuPipeline();

        $this->service->calculer($jeu);

        $ligne = SuiviPeriode::query()->where('jeu_id', $jeu->getKey())->where('mois', '2026-03-01')->first();

        $this->assertContains($ligne->statut, ['securise', 'vigilance', 'risque']);
    }

    /**
     * ET-P03 — LE NOMBRE DE REQUETES DOIT ETRE IDENTIQUE a 10 et a 500
     * pistes : c'est cette EGALITE qui prouve l'absence de N+1, pas le
     * plafond (seuils_qualite.requetes_max_calcul_suivi_periode_pour_N_pistes).
     */
    public function test_le_nombre_de_requetes_est_identique_a_10_et_a_500_pistes(): void
    {
        $jeuA = $this->creerJeu();

        for ($i = 0; $i < 10; $i++) {
            $this->creerPisteAuPipeline();
        }

        DB::enableQueryLog();
        $this->service->calculer($jeuA);
        $requetesA = count(DB::getQueryLog());
        DB::flushQueryLog();
        DB::disableQueryLog();

        $autreGroupe = Groupe::factory()->create();
        $autreFiliale = Filiale::factory()->for($autreGroupe)->create();
        $this->filiale = $autreFiliale;
        $this->tiers = Tiers::factory()->create(['filiale_id' => $autreFiliale->getKey()]);
        $this->commercial = Utilisateur::factory()->create(['filiale_id' => $autreFiliale->getKey()]);
        $this->ligneOffre = LigneOffre::query()->create(['filiale_id' => $autreFiliale->getKey(), 'libelle' => 'Etudes B']);
        $this->bareme = BaremeEntree::query()->create([
            'filiale_id' => $autreFiliale->getKey(),
            'auteur_id' => $this->commercial->getKey(),
            'version' => 1,
            'date_effet' => '2026-01-01',
            'statut' => 'actif',
        ]);
        $this->etape = EtapeBareme::query()->create([
            'filiale_id' => $autreFiliale->getKey(),
            'bareme_id' => $this->bareme->getKey(),
            'rang' => 1,
            'libelle' => 'Qualification',
            'proba_avec_concurrence' => '0.0500',
            'proba_sans_concurrence' => '0.0500',
        ]);

        $jeuB = JeuHypotheses::factory()->actif()->create([
            'filiale_id' => $autreFiliale->getKey(),
            'date_debut' => '2026-01-01',
            'date_fin' => '2026-06-30',
            'objectif_ca' => 1_000_000_000,
        ]);

        for ($i = 0; $i < 500; $i++) {
            $this->creerPisteAuPipeline();
        }

        DB::enableQueryLog();
        $debut500 = microtime(true);
        $this->service->calculer($jeuB);
        $dureeMs500 = (int) ((microtime(true) - $debut500) * 1000);
        $requetesB = count(DB::getQueryLog());
        DB::flushQueryLog();
        DB::disableQueryLog();

        fwrite(STDERR, "\n[ET-P03] SuiviDePeriode::calculer() -- 10 pistes : {$requetesA} requetes -- 500 pistes : {$requetesB} requetes, {$dureeMs500} ms\n");

        $this->assertSame($requetesA, $requetesB, 'Le nombre de requetes doit etre IDENTIQUE quel que soit le nombre de pistes (absence de N+1).');
        $this->assertLessThan(3000, $dureeMs500, 'ET-P03 : moins de 3 s pour une filiale de 500 pistes actives.');
    }

    /**
     * BUG-L4-14, transpose ici : deux filiales portant chacune un jeu actif
     * et des pistes — le calcul de la premiere ne doit inclure AUCUNE piste
     * de la seconde.
     */
    public function test_le_calcul_dune_filiale_nincorpore_aucune_donnee_dune_autre_filiale(): void
    {
        $jeuA = $this->creerJeu();
        $this->creerPisteAuPipeline();

        $autreGroupe = Groupe::factory()->create();
        $autreFiliale = Filiale::factory()->for($autreGroupe)->create();
        $autreTiers = Tiers::factory()->create(['filiale_id' => $autreFiliale->getKey()]);
        $autreCommercial = Utilisateur::factory()->create(['filiale_id' => $autreFiliale->getKey()]);
        $autrePiste = Piste::factory()->create([
            'filiale_id' => $autreFiliale->getKey(),
            'tiers_id' => $autreTiers->getKey(),
            'porteur_id' => $autreCommercial->getKey(),
            'statut' => 'gagnee',
        ]);
        Devis::factory()->create([
            'filiale_id' => $autreFiliale->getKey(),
            'piste_id' => $autrePiste->getKey(),
            'statut' => 'accepte',
            'date_emission' => '2026-03-01',
            'date_acceptation' => '2026-03-05',
            'total_ht' => 777_000_000,
            'total_recurrent_mensuel_ht' => 0,
        ]);

        $this->service->calculer($jeuA);

        $ligne = SuiviPeriode::query()->where('jeu_id', $jeuA->getKey())->where('mois', '2026-03-01')->first();

        $this->assertSame(0, $ligne->ca_signe);
    }
}
