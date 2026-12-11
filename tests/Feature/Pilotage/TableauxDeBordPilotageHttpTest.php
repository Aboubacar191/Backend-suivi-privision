<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\CascadeCalculee;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\EtapeBareme;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Models\RepartitionCommercial;
use Modules\Pilotage\Models\RepartitionMensuelle;
use Modules\Pilotage\Models\SuiviPeriode;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * QA-L7d — PREUVE HTTP des quatre operations de pilotage livrees par L7d :
 * tableauDeBordCommercialPilotage (EF-P8.1), tableauDeBordResponsablePilotage
 * (EF-P8.2), tableauDeBordDirectionPilotage (EF-P8.3) et
 * consulterEvolutionMensuelle (EF-P8.5).
 *
 * consulterPrevisionsGroupe (EF-P8.4) est DEJA prouvee par
 * tests/Feature/Pilotage/PrevisionGroupeTest.php et n'est pas retouchee.
 *
 * TROIS PARTITIONS DE CODE SONT MESUREES ICI PLUTOT QUE RECOPIEES DU
 * CONTRAT : module inactif -> 404 ; ?jeu_id hors perimetre -> 404 (la
 * resolution echoue sous Global Scope) ; ?jeu_id absent et aucun jeu actif
 * -> 409, y compris la ou un refus de role serait 403 sur evolution
 * mensuelle, ou le jeu est resolu AVANT la Policy.
 */
class TableauxDeBordPilotageHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Groupe $groupe;

    private Filiale $filialeA;

    private Filiale $filialeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $this->groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($this->groupe)->create();
        $this->filialeB = Filiale::factory()->for($this->groupe)->create();

        foreach ([$this->filialeA, $this->filialeB] as $filiale) {
            ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'pilotage', 'actif' => true]);
        }
    }

    private function requeteAvec(Utilisateur $utilisateur, ?int $filialeContexte = null): static
    {
        Auth::forgetGuards();

        $requete = $this->withHeader('Authorization', 'Bearer '.$utilisateur->createToken('api')->plainTextToken);

        if ($filialeContexte !== null) {
            $requete = $requete->withHeader('X-Filiale-Id', (string) $filialeContexte);
        }

        return $requete;
    }

    private function utilisateur(Filiale $filiale, string $role, ?Equipe $equipe = null): Utilisateur
    {
        $utilisateur = Utilisateur::factory()->for($filiale, 'filiale')->create([
            'equipe_id' => $equipe?->getKey(),
        ]);
        $utilisateur->assignRole($role);

        return $utilisateur;
    }

    /**
     * LES TROIS TRIGGERS DE GEL DE L6 (ADR-L6-04, ADR-L6-05) REFUSENT TOUTE
     * INSERTION de repartition_mensuelle, repartition_commercial et
     * cascade_calculee des que le jeu n'est plus 'brouillon'. Le jeu nait
     * donc en brouillon, ses lignes filles sont posees, PUIS il est active —
     * exactement l'ordre du cycle de vie reel (EF-P6.5).
     *
     * @param  (callable(JeuHypotheses): void)|null  $enBrouillon
     */
    private function jeuActif(Filiale $filiale, int $objectif = 100_000_000, ?callable $enBrouillon = null): JeuHypotheses
    {
        $jeu = JeuHypotheses::factory()->for($filiale, 'filiale')->create(['objectif_ca' => $objectif]);

        if ($enBrouillon !== null) {
            $enBrouillon($jeu);
        }

        $jeu->update([
            'statut' => 'actif',
            'valide_par' => Utilisateur::factory()->for($filiale, 'filiale')->create()->getKey(),
            'valide_at' => now(),
        ]);

        return $jeu->refresh();
    }

    private function ligneOffre(Filiale $filiale, string $libelle = 'Etudes'): LigneOffre
    {
        return LigneOffre::query()->create([
            'filiale_id' => $filiale->getKey(),
            'libelle' => $libelle,
            'ordre' => 1,
            'actif' => true,
        ]);
    }

    /**
     * Entree au pipeline MINIMALE mais REELLE : sans evaluation, la
     * probabilite courante EST probabilite_base (RG-P08), ce qui rend le
     * CA pondere calculable a la main dans les assertions.
     */
    private function entreeAuPipeline(Filiale $filiale, Piste $piste, LigneOffre $ligneOffre, Utilisateur $auteur, int $montant): EntreePipeline
    {
        // uq_bareme_entree_version : UN SEUL bareme version 1 par filiale.
        [$bareme, $etape] = $this->baremeDe($filiale, $auteur);

        return EntreePipeline::query()->create([
            'filiale_id' => $filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'ligne_offre_id' => $ligneOffre->getKey(),
            'date_entree' => now()->toDateString(),
            'bareme_id' => $bareme->getKey(),
            'etape_bareme_id' => $etape->getKey(),
            'concurrence_a_entree' => 'inconnu',
            'probabilite_base' => '0.2500',
            'plafond' => '0.9000',
            'auteur_id' => $auteur->getKey(),
            'montant_estime' => $montant,
        ]);
    }

    /** @var array<int, array{0: BaremeEntree, 1: EtapeBareme}> */
    private array $baremes = [];

    /**
     * @return array{0: BaremeEntree, 1: EtapeBareme}
     */
    private function baremeDe(Filiale $filiale, Utilisateur $auteur): array
    {
        $cle = (int) $filiale->getKey();

        if (isset($this->baremes[$cle])) {
            return $this->baremes[$cle];
        }

        $bareme = BaremeEntree::query()->create([
            'filiale_id' => $filiale->getKey(),
            'auteur_id' => $auteur->getKey(),
            'version' => 1,
            'statut' => 'actif',
            'date_effet' => now()->toDateString(),
        ]);

        $etape = EtapeBareme::query()->create([
            'filiale_id' => $filiale->getKey(),
            'bareme_id' => $bareme->getKey(),
            'rang' => 1,
            'libelle' => 'Qualification',
            'proba_avec_concurrence' => '0.2500',
            'proba_sans_concurrence' => '0.2500',
        ]);

        return $this->baremes[$cle] = [$bareme, $etape];
    }

    private function piste(Filiale $filiale, Utilisateur $porteur, string $statut = 'en_cours'): Piste
    {
        $tiers = Tiers::factory()->for($filiale, 'filiale')->create();

        return Piste::factory()->for($filiale, 'filiale')->for($tiers, 'tiers')->for($porteur, 'porteur')->create(['statut' => $statut]);
    }

    /**
     * @param  callable(): mixed  $appel
     * @return list<string>
     */
    private function requetesSqlDe(callable $appel): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $appel();

        $journal = DB::getQueryLog();
        DB::disableQueryLog();
        DB::flushQueryLog();

        return array_map(static fn (array $ligne): string => (string) $ligne['query'], $journal);
    }

    // ==================================================================
    // GET /pilotage/tableaux-de-bord/commercial
    // ==================================================================

    public function test_commercial_rend_la_forme_publiee_et_un_pipeline_calculable_a_la_main(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $ligne = $this->ligneOffre($this->filialeA);

        $jeu = $this->jeuActif($this->filialeA, 100_000_000, function (JeuHypotheses $jeu) use ($ligne): void {
            CascadeCalculee::query()->create([
                'filiale_id' => $this->filialeA->getKey(),
                'jeu_id' => $jeu->getKey(),
                'ligne_offre_id' => $ligne->getKey(),
                'objectif_ligne' => 50_000_000,
                'affaires' => 5,
                'offres' => 10,
                'pipeline_requis' => 90_000_000,
                'rdv_requis' => 30,
                'pistes_requises' => 20,
                'calcule_at' => now(),
            ]);
        });

        $piste = $this->piste($this->filialeA, $alice);
        $this->entreeAuPipeline($this->filialeA, $piste, $ligne, $alice, 8_000_000);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/pilotage/tableaux-de-bord/commercial');

        $reponse->assertOk();
        $this->assertSame(
            ['commercial', 'filiale', 'jeu', 'jour_de_reference', 'part_objectif', 'objectif_ca', 'ca_signe', 'ecart_absolu', 'pipeline', 'scores_perimes', 'rythme_requis', 'realise_mois_courant', 'par_ligne_offre'],
            array_keys($reponse->json())
        );
        $reponse->assertJsonPath('commercial.id', $alice->getKey());
        $reponse->assertJsonPath('filiale.id', $this->filialeA->getKey());
        $reponse->assertJsonPath('jeu.id', $jeu->getKey());
        $reponse->assertJsonPath('jeu.objectif_ca', 100_000_000);
        $reponse->assertJsonPath('jour_de_reference', now()->toDateString());
        $reponse->assertJsonPath('pipeline.pistes', 1);
        // valeur = montant_estime (aucun devis emis), RG-P11.
        $reponse->assertJsonPath('pipeline.brut', 8_000_000);
        // ca_pondere = intdiv(8 000 000 x 2500 + 5000, 10000) = 2 000 000.
        $reponse->assertJsonPath('pipeline.pondere', 2_000_000);
        // Aucune evaluation : le score est perime par construction (RG-P07).
        $reponse->assertJsonPath('scores_perimes.nombre', 1);
        $reponse->assertJsonPath('scores_perimes.seuil_jours', 30);
        $this->assertSame(
            ['mois_restants', 'ca_signe', 'affaires', 'offres_emises', 'rdv_effectues', 'pistes_qualifiees'],
            array_keys($reponse->json('rythme_requis'))
        );
        $reponse->assertJsonCount(1, 'par_ligne_offre');
        $reponse->assertJsonPath('par_ligne_offre.0.ligne_offre.id', $ligne->getKey());
        $reponse->assertJsonPath('par_ligne_offre.0.objectif_ligne', 50_000_000);
        $reponse->assertJsonPath('par_ligne_offre.0.pipeline_requis', 90_000_000);
        $reponse->assertJsonPath('par_ligne_offre.0.pipeline_brut', 8_000_000);
        $reponse->assertJsonPath('par_ligne_offre.0.pipeline_pondere', 2_000_000);
        $reponse->assertJsonPath('par_ligne_offre.0.ca_signe', 0);
        // couverture = demiSup(2 000 000 x 10000, 50 000 000) = 400 -> '0.0400'.
        $reponse->assertJsonPath('par_ligne_offre.0.couverture', '0.0400');
        $this->assertIsString($reponse->json('par_ligne_offre.0.couverture'));
    }

    public function test_commercial_ne_voit_jamais_le_pipeline_dune_autre_filiale(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $this->jeuActif($this->filialeA);
        $ligneA = $this->ligneOffre($this->filialeA);
        $pisteA = $this->piste($this->filialeA, $alice);
        $this->entreeAuPipeline($this->filialeA, $pisteA, $ligneA, $alice, 1_000_000);

        $etranger = $this->utilisateur($this->filialeB, 'commercial');
        $ligneB = $this->ligneOffre($this->filialeB, 'Ailleurs');
        foreach (range(1, 3) as $ignore) {
            $pisteB = $this->piste($this->filialeB, $etranger);
            $this->entreeAuPipeline($this->filialeB, $pisteB, $ligneB, $etranger, 50_000_000);
        }

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/pilotage/tableaux-de-bord/commercial');

        $reponse->assertOk();
        $reponse->assertJsonPath('pipeline.pistes', 1);
        $reponse->assertJsonPath('pipeline.brut', 1_000_000);
        $reponse->assertJsonCount(1, 'par_ligne_offre');
        $reponse->assertJsonPath('par_ligne_offre.0.ligne_offre.id', $ligneA->getKey());
    }

    public function test_commercial_sans_pipeline_rend_200_avec_des_montants_a_zero(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $this->jeuActif($this->filialeA);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/pilotage/tableaux-de-bord/commercial');

        $reponse->assertOk();
        $reponse->assertJsonPath('pipeline.pistes', 0);
        $reponse->assertJsonPath('pipeline.brut', 0);
        $reponse->assertJsonPath('pipeline.pondere', 0);
        $reponse->assertJsonPath('par_ligne_offre', []);
    }

    public function test_commercial_qui_designe_un_collegue_recoit_403(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $bob = $this->utilisateur($this->filialeA, 'commercial');
        $this->jeuActif($this->filialeA);

        $this->requeteAvec($alice)
            ->getJson('/api/v1/pilotage/tableaux-de-bord/commercial?commercial_id='.$bob->getKey())
            ->assertStatus(403);
    }

    public function test_commercial_id_inexistant_rend_403_et_non_404(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $this->jeuActif($this->filialeA);

        $this->requeteAvec($alice)
            ->getJson('/api/v1/pilotage/tableaux-de-bord/commercial?commercial_id=987654')
            ->assertStatus(403);
    }

    public function test_commercial_admin_groupe_avec_en_tete_valide_recoit_403(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $this->jeuActif($this->filialeA);

        $this->requeteAvec($admin, $this->filialeA->getKey())
            ->getJson('/api/v1/pilotage/tableaux-de-bord/commercial')
            ->assertStatus(403);
    }

    public function test_commercial_module_pilotage_inactif_rend_404_et_jamais_403(): void
    {
        $filialeSansPilotage = Filiale::factory()->for($this->groupe)->create();
        $alice = $this->utilisateur($filialeSansPilotage, 'commercial');
        $this->jeuActif($filialeSansPilotage);

        $this->requeteAvec($alice)
            ->getJson('/api/v1/pilotage/tableaux-de-bord/commercial')
            ->assertStatus(404);
    }

    public function test_commercial_sans_jeu_actif_rend_409_aucun_jeu_actif(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/pilotage/tableaux-de-bord/commercial');

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'aucun_jeu_actif');
    }

    public function test_commercial_jeu_id_hors_perimetre_rend_404_et_non_409(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $this->jeuActif($this->filialeA);
        $jeuAilleurs = $this->jeuActif($this->filialeB);

        $this->requeteAvec($alice)
            ->getJson('/api/v1/pilotage/tableaux-de-bord/commercial?jeu_id='.$jeuAilleurs->getKey())
            ->assertStatus(404);
    }

    public function test_commercial_jeu_id_non_entier_rend_422(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $this->jeuActif($this->filialeA);

        $this->requeteAvec($alice)
            ->getJson('/api/v1/pilotage/tableaux-de-bord/commercial?jeu_id=abc')
            ->assertStatus(422);
    }

    public function test_commercial_sans_jeton_rend_401(): void
    {
        $this->getJson('/api/v1/pilotage/tableaux-de-bord/commercial')->assertStatus(401);
    }

    public function test_commercial_nombre_de_requetes_identique_entre_petit_et_grand_volume(): void
    {
        $petit = $this->utilisateur($this->filialeA, 'commercial');
        $grand = $this->utilisateur($this->filialeA, 'commercial');
        $this->jeuActif($this->filialeA);
        $ligne = $this->ligneOffre($this->filialeA);

        foreach (range(1, 2) as $ignore) {
            $this->entreeAuPipeline($this->filialeA, $this->piste($this->filialeA, $petit), $ligne, $petit, 1_000_000);
        }
        foreach (range(1, 20) as $ignore) {
            $this->entreeAuPipeline($this->filialeA, $this->piste($this->filialeA, $grand), $ligne, $grand, 1_000_000);
        }

        // CHAUFFE HORS MESURE : le cache de permissions spatie se remplit a
        // la PREMIERE verification de role du processus. Sans elle, la
        // mesure compterait cette asymetrie de cache et non un N+1.
        $this->requeteAvec($petit)->getJson('/api/v1/pilotage/tableaux-de-bord/commercial')->assertOk();
        $this->requeteAvec($grand)->getJson('/api/v1/pilotage/tableaux-de-bord/commercial')->assertOk();

        $requetesPetit = $this->requetesSqlDe(function () use ($petit): void {
            $this->requeteAvec($petit)->getJson('/api/v1/pilotage/tableaux-de-bord/commercial')->assertOk();
        });
        $requetesGrand = $this->requetesSqlDe(function () use ($grand): void {
            $this->requeteAvec($grand)->getJson('/api/v1/pilotage/tableaux-de-bord/commercial')->assertOk();
        });

        fwrite(STDERR, sprintf(
            "\n[ET-P03] GET /pilotage/tableaux-de-bord/commercial -- 2 pistes au pipeline : %d requetes -- 20 : %d requetes\n",
            count($requetesPetit),
            count($requetesGrand)
        ));

        $this->assertSame(
            count($requetesPetit),
            count($requetesGrand),
            'ET-P03 : 2 pistes au pipeline -> '.count($requetesPetit).' requetes, 20 -> '.count($requetesGrand)
        );
    }

    // ==================================================================
    // GET /pilotage/tableaux-de-bord/responsable
    // ==================================================================

    public function test_responsable_rend_la_forme_publiee_et_une_ligne_par_membre(): void
    {
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial', $equipe);
        $membre = $this->utilisateur($this->filialeA, 'commercial', $equipe);
        $horsEquipe = $this->utilisateur($this->filialeA, 'commercial');

        $this->jeuActif($this->filialeA, 100_000_000, function (JeuHypotheses $jeu) use ($membre): void {
            RepartitionCommercial::query()->create([
                'filiale_id' => $this->filialeA->getKey(),
                'jeu_id' => $jeu->getKey(),
                'utilisateur_id' => $membre->getKey(),
                'part' => '0.5000',
            ]);
        });

        $ligne = $this->ligneOffre($this->filialeA);
        $this->entreeAuPipeline($this->filialeA, $this->piste($this->filialeA, $membre), $ligne, $membre, 4_000_000);

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/pilotage/tableaux-de-bord/responsable');

        $reponse->assertOk();
        $this->assertSame(
            ['equipe', 'filiale', 'jeu', 'jour_de_reference', 'totaux', 'par_commercial'],
            array_keys($reponse->json())
        );
        $reponse->assertJsonPath('equipe.id', $equipe->getKey());
        $reponse->assertJsonPath('totaux.pistes', 1);
        $reponse->assertJsonPath('totaux.brut', 4_000_000);
        // intdiv(4 000 000 x 2500 + 5000, 10000) = 1 000 000.
        $reponse->assertJsonPath('totaux.pondere', 1_000_000);

        $ids = array_column(array_column($reponse->json('par_commercial'), 'commercial'), 'id');
        $this->assertContains($membre->getKey(), $ids);
        $this->assertContains($responsable->getKey(), $ids);
        $this->assertNotContains($horsEquipe->getKey(), $ids, 'un commercial hors equipe ne figure jamais ici');

        $rangMembre = (string) array_search($membre->getKey(), $ids, true);
        $rangResponsable = (string) array_search($responsable->getKey(), $ids, true);

        // part_objectif ASSIGNEE : objectif = demiSup(100 000 000 x 5000, 10000) = 50 000 000.
        $reponse->assertJsonPath('par_commercial.'.$rangMembre.'.part_objectif', '0.5000');
        $reponse->assertJsonPath('par_commercial.'.$rangMembre.'.objectif_ca', 50_000_000);
        $reponse->assertJsonPath('par_commercial.'.$rangMembre.'.ca_signe', 0);
        $reponse->assertJsonPath('par_commercial.'.$rangMembre.'.ecart_absolu', -50_000_000);
        $reponse->assertJsonPath('par_commercial.'.$rangMembre.'.pipeline.brut', 4_000_000);

        // AUCUNE part assignee : null dit « aucun objectif ne vous a ete
        // assigne », et surtout pas 0 qui se lirait « votre objectif est nul ».
        $reponse->assertJsonPath('par_commercial.'.$rangResponsable.'.part_objectif', null);
        $reponse->assertJsonPath('par_commercial.'.$rangResponsable.'.objectif_ca', null);
        $reponse->assertJsonPath('par_commercial.'.$rangResponsable.'.ecart_absolu', null);
        $reponse->assertJsonPath('par_commercial.'.$rangResponsable.'.pipeline.brut', 0);
    }

    public function test_responsable_ne_voit_jamais_une_equipe_dune_autre_filiale(): void
    {
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');
        $this->jeuActif($this->filialeA);

        $etranger = $this->utilisateur($this->filialeB, 'commercial');
        $ligneB = $this->ligneOffre($this->filialeB);
        $this->entreeAuPipeline($this->filialeB, $this->piste($this->filialeB, $etranger), $ligneB, $etranger, 90_000_000);

        $reponse = $this->requeteAvec($dg)->getJson('/api/v1/pilotage/tableaux-de-bord/responsable');

        $reponse->assertOk();
        $reponse->assertJsonPath('totaux.brut', 0);
        $ids = array_column(array_column($reponse->json('par_commercial'), 'commercial'), 'id');
        $this->assertNotContains($etranger->getKey(), $ids);
    }

    public function test_responsable_equipe_id_hors_perimetre_rend_200_vide_et_jamais_403(): void
    {
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');
        $this->jeuActif($this->filialeA);
        $equipeAilleurs = Equipe::factory()->for($this->filialeB, 'filiale')->create();

        $reponse = $this->requeteAvec($dg)
            ->getJson('/api/v1/pilotage/tableaux-de-bord/responsable?equipe_id='.$equipeAilleurs->getKey());

        $reponse->assertOk();
        $reponse->assertJsonPath('par_commercial', []);
        $reponse->assertJsonPath('totaux.pistes', 0);
    }

    public function test_responsable_refuse_un_commercial_en_403(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $this->jeuActif($this->filialeA);

        $this->requeteAvec($alice)
            ->getJson('/api/v1/pilotage/tableaux-de-bord/responsable')
            ->assertStatus(403);
    }

    public function test_responsable_refuse_un_admin_groupe_en_403(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $this->jeuActif($this->filialeA);

        $this->requeteAvec($admin, $this->filialeA->getKey())
            ->getJson('/api/v1/pilotage/tableaux-de-bord/responsable')
            ->assertStatus(403);
    }

    public function test_responsable_module_inactif_rend_404(): void
    {
        $filialeSansPilotage = Filiale::factory()->for($this->groupe)->create();
        $dg = $this->utilisateur($filialeSansPilotage, 'dg_filiale');

        $this->requeteAvec($dg)
            ->getJson('/api/v1/pilotage/tableaux-de-bord/responsable')
            ->assertStatus(404);
    }

    public function test_responsable_sans_jeu_actif_rend_409(): void
    {
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');

        $reponse = $this->requeteAvec($dg)->getJson('/api/v1/pilotage/tableaux-de-bord/responsable');

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'aucun_jeu_actif');
    }

    public function test_responsable_parametre_non_entier_rend_422(): void
    {
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');
        $this->jeuActif($this->filialeA);

        $this->requeteAvec($dg)
            ->getJson('/api/v1/pilotage/tableaux-de-bord/responsable?equipe_id=abc')
            ->assertStatus(422);
    }

    public function test_responsable_nombre_de_requetes_identique_entre_trois_et_trente_membres(): void
    {
        $petiteEquipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $grandeEquipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');
        $this->jeuActif($this->filialeA);

        foreach (range(1, 3) as $ignore) {
            $this->utilisateur($this->filialeA, 'commercial', $petiteEquipe);
        }
        foreach (range(1, 30) as $ignore) {
            $this->utilisateur($this->filialeA, 'commercial', $grandeEquipe);
        }

        // CHAUFFE HORS MESURE du cache de permissions spatie.
        $this->requeteAvec($dg)->getJson('/api/v1/pilotage/tableaux-de-bord/responsable?equipe_id='.$petiteEquipe->getKey())->assertOk();

        $requetesPetite = $this->requetesSqlDe(function () use ($dg, $petiteEquipe): void {
            $this->requeteAvec($dg)->getJson('/api/v1/pilotage/tableaux-de-bord/responsable?equipe_id='.$petiteEquipe->getKey())->assertOk();
        });
        $requetesGrande = $this->requetesSqlDe(function () use ($dg, $grandeEquipe): void {
            $this->requeteAvec($dg)->getJson('/api/v1/pilotage/tableaux-de-bord/responsable?equipe_id='.$grandeEquipe->getKey())->assertOk();
        });

        fwrite(STDERR, sprintf(
            "\n[ET-P03] GET /pilotage/tableaux-de-bord/responsable -- 3 membres : %d requetes -- 30 membres : %d requetes\n",
            count($requetesPetite),
            count($requetesGrande)
        ));

        $this->assertSame(
            count($requetesPetite),
            count($requetesGrande),
            '3 membres -> '.count($requetesPetite).' requetes, 30 membres -> '.count($requetesGrande)
        );
    }

    // ==================================================================
    // GET /pilotage/tableaux-de-bord/direction
    // ==================================================================

    public function test_direction_rend_la_forme_publiee_et_lit_les_grandeurs_figees_de_l6(): void
    {
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');
        $jeu = $this->jeuActif($this->filialeA);

        SuiviPeriode::factory()->for($this->filialeA, 'filiale')->for($jeu, 'jeu')->vigilance()->create([
            'mois' => now()->startOfMonth()->toDateString(),
            'ca_signe' => 25_000_000,
            'pipeline_brut' => 60_000_000,
            'pipeline_pondere' => 15_000_000,
        ]);

        $reponse = $this->requeteAvec($dg)->getJson('/api/v1/pilotage/tableaux-de-bord/direction');

        $reponse->assertOk();
        $this->assertSame(
            ['filiale', 'jeu', 'jour_de_reference', 'objectif_ca', 'ca_signe', 'ecart_absolu', 'ecart_relatif', 'couverture_pipeline', 'statut_courant', 'par_ligne_offre'],
            array_keys($reponse->json())
        );
        $reponse->assertJsonPath('filiale.id', $this->filialeA->getKey());
        $reponse->assertJsonPath('objectif_ca', 100_000_000);
        $reponse->assertJsonPath('ca_signe', 25_000_000);
        $reponse->assertJsonPath('ecart_absolu', -75_000_000);
        // demiSup(75 000 000 x 10000, 100 000 000) = 7500 -> '-0.7500'.
        $reponse->assertJsonPath('ecart_relatif', '-0.7500');
        $reponse->assertJsonPath('couverture_pipeline.pipeline_pondere', 0);
        $reponse->assertJsonPath('couverture_pipeline.ca_restant', 75_000_000);
        $reponse->assertJsonPath('couverture_pipeline.ratio', '0.0000');
        $reponse->assertJsonPath('statut_courant', 'vigilance');
    }

    public function test_direction_sans_instantane_rend_statut_null_et_jamais_securise(): void
    {
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');
        $this->jeuActif($this->filialeA);

        $reponse = $this->requeteAvec($dg)->getJson('/api/v1/pilotage/tableaux-de-bord/direction');

        $reponse->assertOk();
        $reponse->assertJsonPath('statut_courant', null);
        $reponse->assertJsonPath('ca_signe', 0);
        $reponse->assertJsonPath('couverture_pipeline.pipeline_pondere', 0);
    }

    public function test_direction_ne_lit_jamais_le_suivi_dune_autre_filiale(): void
    {
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');
        $jeuA = $this->jeuActif($this->filialeA);
        $jeuB = $this->jeuActif($this->filialeB, 900_000_000);

        SuiviPeriode::factory()->for($this->filialeB, 'filiale')->for($jeuB, 'jeu')->create([
            'mois' => now()->startOfMonth()->toDateString(),
            'ca_signe' => 700_000_000,
        ]);

        $reponse = $this->requeteAvec($dg)->getJson('/api/v1/pilotage/tableaux-de-bord/direction');

        $reponse->assertOk();
        $reponse->assertJsonPath('jeu.id', $jeuA->getKey());
        $reponse->assertJsonPath('objectif_ca', 100_000_000);
        $reponse->assertJsonPath('ca_signe', 0);
    }

    public function test_direction_refuse_un_responsable_commercial_en_403(): void
    {
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial', $equipe);
        $this->jeuActif($this->filialeA);

        $this->requeteAvec($responsable)
            ->getJson('/api/v1/pilotage/tableaux-de-bord/direction')
            ->assertStatus(403);
    }

    public function test_direction_refuse_un_commercial_en_403(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $this->jeuActif($this->filialeA);

        $this->requeteAvec($alice)
            ->getJson('/api/v1/pilotage/tableaux-de-bord/direction')
            ->assertStatus(403);
    }

    public function test_direction_refuse_un_admin_groupe_en_403(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $this->jeuActif($this->filialeA);

        $this->requeteAvec($admin, $this->filialeA->getKey())
            ->getJson('/api/v1/pilotage/tableaux-de-bord/direction')
            ->assertStatus(403);
    }

    public function test_direction_module_inactif_rend_404(): void
    {
        $filialeSansPilotage = Filiale::factory()->for($this->groupe)->create();
        $dg = $this->utilisateur($filialeSansPilotage, 'dg_filiale');
        $this->jeuActif($filialeSansPilotage);

        $this->requeteAvec($dg)
            ->getJson('/api/v1/pilotage/tableaux-de-bord/direction')
            ->assertStatus(404);
    }

    public function test_direction_sans_jeu_actif_rend_409(): void
    {
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');

        $reponse = $this->requeteAvec($dg)->getJson('/api/v1/pilotage/tableaux-de-bord/direction');

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'aucun_jeu_actif');
    }

    public function test_direction_jeu_id_hors_perimetre_rend_404(): void
    {
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');
        $this->jeuActif($this->filialeA);
        $jeuAilleurs = $this->jeuActif($this->filialeB);

        $this->requeteAvec($dg)
            ->getJson('/api/v1/pilotage/tableaux-de-bord/direction?jeu_id='.$jeuAilleurs->getKey())
            ->assertStatus(404);
    }

    public function test_direction_sans_jeton_rend_401(): void
    {
        $this->getJson('/api/v1/pilotage/tableaux-de-bord/direction')->assertStatus(401);
    }

    // ==================================================================
    // GET /pilotage/evolution-mensuelle
    // ==================================================================

    public function test_evolution_mensuelle_rend_la_serie_cumulee_et_propage_le_null(): void
    {
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');

        $mois = [];
        foreach (range(0, 3) as $decalage) {
            $mois[$decalage] = now()->startOfMonth()->addMonths($decalage)->toDateString();
        }

        $jeu = $this->jeuActif($this->filialeA, 100_000_000, function (JeuHypotheses $jeu) use ($mois): void {
            foreach ($mois as $moisCourant) {
                RepartitionMensuelle::query()->create([
                    'filiale_id' => $this->filialeA->getKey(),
                    'jeu_id' => $jeu->getKey(),
                    'mois' => $moisCourant,
                    'poids' => '0.2500',
                ]);
            }
        });

        SuiviPeriode::factory()->for($this->filialeA, 'filiale')->for($jeu, 'jeu')->create([
            'mois' => $mois[0], 'ca_signe' => 10_000_000, 'pipeline_brut' => 20_000_000, 'pipeline_pondere' => 5_000_000,
        ]);
        // LE MOIS 1 N'A AUCUN INSTANTANE : le cumul est rompu a partir de la.
        SuiviPeriode::factory()->for($this->filialeA, 'filiale')->for($jeu, 'jeu')->create([
            'mois' => $mois[2], 'ca_signe' => 7_000_000, 'pipeline_brut' => 30_000_000, 'pipeline_pondere' => 9_000_000,
        ]);

        $reponse = $this->requeteAvec($dg)->getJson('/api/v1/pilotage/evolution-mensuelle');

        $reponse->assertOk();
        $this->assertSame(['filiale', 'jeu', 'jour_de_reference', 'mois'], array_keys($reponse->json()));
        $reponse->assertJsonCount(4, 'mois');

        // objectif_mensuel = demiSup(100 000 000 x 2500, 10000) = 25 000 000.
        $reponse->assertJsonPath('mois.0.mois', $mois[0]);
        $reponse->assertJsonPath('mois.0.objectif_mensuel', 25_000_000);
        $reponse->assertJsonPath('mois.0.objectif_cumule', 25_000_000);
        $reponse->assertJsonPath('mois.0.ca_signe_mensuel', 10_000_000);
        $reponse->assertJsonPath('mois.0.ca_signe_cumule', 10_000_000);
        $reponse->assertJsonPath('mois.0.ecart_cumule', -15_000_000);
        // demiSup(15 000 000 x 10000, 25 000 000) = 6000 -> '-0.6000'.
        $reponse->assertJsonPath('mois.0.ecart_relatif_cumule', '-0.6000');
        $reponse->assertJsonPath('mois.0.pipeline_pondere', 5_000_000);

        $reponse->assertJsonPath('mois.1.objectif_cumule', 50_000_000);
        $reponse->assertJsonPath('mois.1.ca_signe_mensuel', null);
        $reponse->assertJsonPath('mois.1.ca_signe_cumule', null);
        $reponse->assertJsonPath('mois.1.ecart_cumule', null);
        $reponse->assertJsonPath('mois.1.ecart_relatif_cumule', null);
        $reponse->assertJsonPath('mois.1.pipeline_pondere', null);

        // ARB-L7-08 : le null SE PROPAGE — le mois 2 a pourtant un instantane.
        $reponse->assertJsonPath('mois.2.ca_signe_mensuel', 7_000_000);
        $reponse->assertJsonPath('mois.2.ca_signe_cumule', null);
        $reponse->assertJsonPath('mois.2.pipeline_pondere', 9_000_000);

        $reponse->assertJsonPath('mois.3.objectif_cumule', 100_000_000);
        $reponse->assertJsonPath('mois.3.ca_signe_cumule', null);
    }

    /**
     * ECART MESURE, NON CORRIGE — API-L7 (schema EvolutionMensuelle) ecrit :
     * « LA SERIE EST COMPLETE ET ORDONNEE : tous les mois entre
     * jeu.date_debut et jeu.date_fin y figurent ». Le code livre construit
     * la serie a partir de pilotage_repartition_mensuelle SEULE : un jeu
     * actif SANS repartition mensuelle rend mois = [], et non la serie
     * complete de sa periode. Ce test FIGE LE COMPORTEMENT OBSERVE et nomme
     * l'ecart ; il ne le valide pas.
     */
    public function test_ecart_evolution_mensuelle_sans_repartition_rend_une_serie_vide(): void
    {
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');
        $jeu = $this->jeuActif($this->filialeA);

        $this->assertTrue(
            $jeu->date_fin->greaterThan($jeu->date_debut),
            'le jeu couvre bien plusieurs mois : la serie attendue par le contrat serait non vide'
        );

        $reponse = $this->requeteAvec($dg)->getJson('/api/v1/pilotage/evolution-mensuelle');

        $reponse->assertOk();
        $reponse->assertJsonPath('mois', []);
    }

    public function test_evolution_mensuelle_refuse_un_commercial_sans_ligne_de_repartition_en_403(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $this->jeuActif($this->filialeA);

        $this->requeteAvec($alice)
            ->getJson('/api/v1/pilotage/evolution-mensuelle')
            ->assertStatus(403);
    }

    public function test_evolution_mensuelle_accepte_un_commercial_porteur_dune_part(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');

        $jeu = $this->jeuActif($this->filialeA, 100_000_000, function (JeuHypotheses $jeu) use ($alice): void {
            RepartitionCommercial::query()->create([
                'filiale_id' => $this->filialeA->getKey(),
                'jeu_id' => $jeu->getKey(),
                'utilisateur_id' => $alice->getKey(),
                'part' => '1.0000',
            ]);
        });

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/pilotage/evolution-mensuelle');

        $reponse->assertOk();
        $reponse->assertJsonPath('jeu.id', $jeu->getKey());
    }

    /**
     * ECART MESURE, NON CORRIGE — API-L7 (403 de consulterEvolutionMensuelle)
     * annonce que la branche 'admin_groupe' => false de
     * TableauDeBordPolicy::voirEvolution() rend 403. LE CODE REELLEMENT
     * OBSERVE EST 409 'aucun_jeu_actif' : le jeu est resolu AVANT la Policy,
     * et il l'est sous le Global Scope COMMERCIAL, dont admin_groupe est
     * exclu par absence d'octroi (ADR-L1-11, perimetreCommercial() = []).
     * La Policy n'est donc JAMAIS atteinte pour ce role, exactement comme
     * les six operations a {id} de L4 mesurees en 404 plutot qu'en 403.
     *
     * L'EFFET DE CONFIDENTIALITE EST LE BON (aucune information sur
     * l'existence du jeu n'est rendue), mais le contrat publie un code qui
     * n'est jamais rendu. Ce test FIGE LE COMPORTEMENT OBSERVE ; l'arbitrage
     * appartient au chef de projet.
     */
    public function test_ecart_evolution_mensuelle_admin_groupe_est_refuse_en_409_et_non_en_403(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $this->jeuActif($this->filialeA);

        $reponse = $this->requeteAvec($admin, $this->filialeA->getKey())
            ->getJson('/api/v1/pilotage/evolution-mensuelle');

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'aucun_jeu_actif');
    }

    public function test_evolution_mensuelle_dirigeant_groupe_hors_perimetre_est_refuse(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $this->filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $this->jeuActif($this->filialeB);

        // X-Filiale-Id hors du perimetre de supervision : 403 rendu par
        // ContexteFiliale, AVANT toute resolution de jeu.
        $this->requeteAvec($dirigeant, $this->filialeB->getKey())
            ->getJson('/api/v1/pilotage/evolution-mensuelle')
            ->assertStatus(403);
    }

    public function test_evolution_mensuelle_module_inactif_rend_404(): void
    {
        $filialeSansPilotage = Filiale::factory()->for($this->groupe)->create();
        $dg = $this->utilisateur($filialeSansPilotage, 'dg_filiale');
        $this->jeuActif($filialeSansPilotage);

        $this->requeteAvec($dg)
            ->getJson('/api/v1/pilotage/evolution-mensuelle')
            ->assertStatus(404);
    }

    public function test_evolution_mensuelle_sans_jeu_actif_rend_409_avant_toute_policy(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/pilotage/evolution-mensuelle');

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'aucun_jeu_actif');
    }

    public function test_evolution_mensuelle_jeu_id_hors_perimetre_rend_404(): void
    {
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');
        $this->jeuActif($this->filialeA);
        $jeuAilleurs = $this->jeuActif($this->filialeB);

        $this->requeteAvec($dg)
            ->getJson('/api/v1/pilotage/evolution-mensuelle?jeu_id='.$jeuAilleurs->getKey())
            ->assertStatus(404);
    }

    public function test_evolution_mensuelle_jeu_id_non_entier_rend_422(): void
    {
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');
        $this->jeuActif($this->filialeA);

        $this->requeteAvec($dg)
            ->getJson('/api/v1/pilotage/evolution-mensuelle?jeu_id=abc')
            ->assertStatus(422);
    }

    public function test_evolution_mensuelle_sans_jeton_rend_401(): void
    {
        $this->getJson('/api/v1/pilotage/evolution-mensuelle')->assertStatus(401);
    }
}
