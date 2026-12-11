<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\ActionSuivi;
use Modules\Suivi\Models\AffectationCompte;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L7 operationId=tableauDeBordGroupeSuivi — GET /suivi/tableaux-de-bord/
 * groupe (EF-12.3, ARCHI-L7-ADDENDUM, ADR-L7-11).
 *
 * T2 de preuve_par_inversion, COTE SUIVI — mise en place EXACTE de
 * l'addendum : trois filiales A, B, C, module actif sur les trois, un
 * dirigeant_groupe PUR (pas de cumul, PIEGE NOMME : ce compte n'est PAS le
 * bon temoin du whereIn explicite, voir tests/Feature/Core/
 * PerimetreDeConsolidationTest.php pour T3, le vrai temoin), perimetre =
 * [A] SEULE. Donnees dans les trois filiales, en nombres DIFFERENTS et
 * connus.
 */
class TableauDeBordGroupeTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    public function test_t2_dirigeant_groupe_ne_consolide_que_son_perimetre(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        $filialeC = Filiale::factory()->for($groupe)->create();

        foreach ([$filialeA, $filialeB, $filialeC] as $filiale) {
            ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);
        }

        // A : 2 pistes (1 gagnee), 3 activites, 2 devis emis (1 accepte).
        Piste::factory()->for($filialeA, 'filiale')->count(2)->sequence(['statut' => 'gagnee'], ['statut' => 'en_cours'])->create();
        Activite::factory()->for($filialeA, 'filiale')->count(3)->create();
        Devis::factory()->for($filialeA, 'filiale')->emis()->create(['statut' => 'accepte', 'date_acceptation' => now()->toDateString()]);
        Devis::factory()->for($filialeA, 'filiale')->emis()->create();

        // B : 5 pistes, 1 activite, 1 devis emis — DOIT ETRE ABSENT.
        Piste::factory()->for($filialeB, 'filiale')->count(5)->create();
        Activite::factory()->for($filialeB, 'filiale')->count(1)->create();
        Devis::factory()->for($filialeB, 'filiale')->emis()->create();

        // C : 9 pistes — DOIT ETRE ABSENT.
        Piste::factory()->for($filialeC, 'filiale')->count(9)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertOk();
        $reponse->assertJsonCount(1, 'par_filiale');
        $reponse->assertJsonPath('filiales_retenues', 1);
        $reponse->assertJsonPath('par_filiale.0.filiale.id', $filialeA->getKey());
        $reponse->assertJsonPath('par_filiale.0.pistes', 2);
        $reponse->assertJsonPath('par_filiale.0.pistes_gagnees', 1);
        $reponse->assertJsonPath('par_filiale.0.activites', 3);
        $reponse->assertJsonPath('par_filiale.0.devis_emis', 2);
        $reponse->assertJsonPath('par_filiale.0.montant_devis_acceptes', 1000000);
        $reponse->assertJsonPath('totaux.pistes', 2);
        $reponse->assertJsonPath('totaux.activites', 3);
        $reponse->assertJsonPath('totaux.devis_emis', 2);

        // AUCUN IDENTIFIANT DE B NI DE C n'apparait nulle part.
        $corps = $reponse->json();
        $filialesRendues = array_column($corps['par_filiale'], 'filiale');
        $idsRendus = array_column($filialesRendues, 'id');
        $this->assertNotContains($filialeB->getKey(), $idsRendus);
        $this->assertNotContains($filialeC->getKey(), $idsRendus);
    }

    public function test_perimetre_vide_rend_404(): void
    {
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertStatus(404);
    }

    public function test_role_non_dirigeant_groupe_rend_404(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertStatus(404);
    }

    // X-Filiale-Id RETRECIT (ADR-L7-11) : dans le perimetre -> consolidation
    // sur cette seule filiale, JAMAIS 403.
    public function test_x_filiale_id_dans_le_perimetre_retrecit(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        foreach ([$filialeA, $filialeB] as $filiale) {
            ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);
        }

        Piste::factory()->for($filialeA, 'filiale')->count(1)->create();
        Piste::factory()->for($filialeB, 'filiale')->count(4)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        foreach ([$filialeA, $filialeB] as $filiale) {
            PerimetreSupervision::query()->create([
                'utilisateur_id' => $dirigeant->getKey(),
                'filiale_id' => $filiale->getKey(),
                'attribue_par' => $admin->getKey(),
                'attribue_at' => now(),
            ]);
        }

        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->withHeader('X-Filiale-Id', (string) $filialeA->getKey())
            ->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertOk();
        $reponse->assertJsonCount(1, 'par_filiale');
        $reponse->assertJsonPath('par_filiale.0.filiale.id', $filialeA->getKey());
        $reponse->assertJsonPath('par_filiale.0.pistes', 1);
    }

    // X-Filiale-Id HORS perimetre -> 403 ET journalise (ContexteFiliale,
    // INCHANGE — la cause (2) survit sur cette route de consolidation).
    public function test_x_filiale_id_hors_perimetre_rend_403(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeHorsPerimetre = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filialeA->getKey(), 'module' => 'suivi', 'actif' => true]);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->withHeader('X-Filiale-Id', (string) $filialeHorsPerimetre->getKey())
            ->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertStatus(403);
    }

    // ?filiale_id EST INTERSECTE et ne rend JAMAIS 403.
    public function test_filtre_filiale_id_hors_perimetre_rend_200_vide(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeHorsPerimetre = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filialeA->getKey(), 'module' => 'suivi', 'actif' => true]);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/suivi/tableaux-de-bord/groupe?filiale_id[]='.$filialeHorsPerimetre->getKey());

        $reponse->assertOk();
        $reponse->assertJsonPath('filiales_retenues', 0);
        $reponse->assertJsonCount(0, 'par_filiale');
    }

    /**
     * ADDENDUM (mission BACKEND-suivi, 13/10/2026, ecart maquettes 13/15
     * « groupe ») — QUATRE CHAMPS AJOUTES A LigneConsolidationSuivi/
     * TotauxConsolidationSuivi (commerciaux, portefeuille, actions_en_retard,
     * nouveaux_clients) PLUS 'evolution_mensuelle' AU NIVEAU RACINE,
     * chacun avec un compte CONNU ET CONTROLE.
     */
    public function test_champs_additifs_commerciaux_portefeuille_actions_retard_nouveaux_clients_et_evolution_mensuelle(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filialeA->getKey(), 'module' => 'suivi', 'actif' => true]);

        // commerciaux : 2 comptes de role 'commercial' dans A, un dg_filiale
        // qui ne doit PAS etre compte.
        $commercial1 = Utilisateur::factory()->create(['filiale_id' => $filialeA->getKey()]);
        $commercial1->assignRole('commercial');
        $commercial2 = Utilisateur::factory()->create(['filiale_id' => $filialeA->getKey()]);
        $commercial2->assignRole('commercial');
        $dgFiliale = Utilisateur::factory()->create(['filiale_id' => $filialeA->getKey()]);
        $dgFiliale->assignRole('dg_filiale');

        // portefeuille : 3 comptes ACTIFS (statut par defaut de la factory,
        // 'affectee'), 1 CLOTURE (TERMINAL, pas compte).
        AffectationCompte::factory()->for($filialeA, 'filiale')->count(3)->create(['commercial_id' => $commercial1->getKey()]);
        AffectationCompte::factory()->for($filialeA, 'filiale')->create(['commercial_id' => $commercial1->getKey(), 'statut' => 'cloturee_succes', 'cloture_at' => now()]);

        // actions_en_retard (RG-12) : 2 EN RETARD (ouverte, echeance passee),
        // 1 ouverte mais A VENIR (pas en retard), 1 REALISEE malgre une
        // echeance passee (terminee, jamais en retard).
        ActionSuivi::factory()->for($filialeA, 'filiale')->count(2)->create(['statut' => 'a_faire', 'echeance' => now()->subDays(2)->toDateString()]);
        ActionSuivi::factory()->for($filialeA, 'filiale')->create(['statut' => 'a_faire', 'echeance' => now()->addDays(2)->toDateString()]);
        ActionSuivi::factory()->for($filialeA, 'filiale')->create(['statut' => 'realisee', 'echeance' => now()->subDays(5)->toDateString()]);

        // nouveaux_clients : 2 CONVERTIS dans la fenetre [du, au], 1 CONVERTI
        // HORS FENETRE (trop ancien), 1 PROSPECT jamais converti.
        Tiers::factory()->for($filialeA, 'filiale')->client()->count(2)->create(['converti_at' => now()->toDateString()]);
        Tiers::factory()->for($filialeA, 'filiale')->client()->create(['converti_at' => now()->subMonths(2)->toDateString()]);
        Tiers::factory()->for($filialeA, 'filiale')->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $du = now()->subDays(10)->toDateString();
        $au = now()->toDateString();

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/suivi/tableaux-de-bord/groupe?du='.$du.'&au='.$au);

        $reponse->assertOk();
        $reponse->assertJsonPath('par_filiale.0.commerciaux', 2);
        $reponse->assertJsonPath('par_filiale.0.portefeuille', 3);
        $reponse->assertJsonPath('par_filiale.0.actions_en_retard', 2);
        $reponse->assertJsonPath('par_filiale.0.nouveaux_clients', 2);
        $reponse->assertJsonPath('totaux.commerciaux', 2);
        $reponse->assertJsonPath('totaux.portefeuille', 3);
        $reponse->assertJsonPath('totaux.actions_en_retard', 2);
        $reponse->assertJsonPath('totaux.nouveaux_clients', 2);

        $reponse->assertJsonCount(6, 'evolution_mensuelle');
        $corps = $reponse->json();
        $this->assertArrayHasKey('mois', $corps['evolution_mensuelle'][0]);
        $this->assertArrayHasKey('devis_emis', $corps['evolution_mensuelle'][0]);
        $this->assertArrayHasKey('devis_acceptes', $corps['evolution_mensuelle'][0]);
    }

    // ==================================================================
    // ADDENDUM (mission BI dirigeant_groupe, 14/10/2026, decision
    // utilisateur explicite, docs/decisions.md) — sept champs ajoutes a
    // LigneConsolidationSuivi : dg, ville, pistes_par_statut,
    // evolution_mensuelle (par filiale), meilleur_commercial, situation,
    // points_attention.
    // ==================================================================

    /**
     * dg : DEPARTAGE DETERMINISTE PAR id LE PLUS ANCIEN quand plusieurs
     * comptes portent le role dg_filiale pour la meme filiale.
     */
    public function test_dg_departage_par_id_le_plus_ancien_quand_plusieurs_titulaires(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        $premierDg = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $premierDg->assignRole('dg_filiale');
        $secondDg = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $secondDg->assignRole('dg_filiale');

        $dirigeant = $this->dirigeantAvecPerimetre($filiale);

        $reponse = $this->requeteDirigeant($dirigeant)->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertOk();
        $reponse->assertJsonPath('par_filiale.0.dg.id', $premierDg->getKey());
    }

    public function test_dg_est_null_quand_la_filiale_n_a_aucun_titulaire(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        $dirigeant = $this->dirigeantAvecPerimetre($filiale);

        $reponse = $this->requeteDirigeant($dirigeant)->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertOk();
        $reponse->assertJsonPath('par_filiale.0.dg', null);
    }

    /**
     * ville : core_filiale.ville, null par defaut, exposee telle quelle.
     */
    public function test_ville_est_exposee_et_null_par_defaut(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeAvecVille = Filiale::factory()->for($groupe)->create(['ville' => 'Abidjan']);
        $filialeSansVille = Filiale::factory()->for($groupe)->create();
        foreach ([$filialeAvecVille, $filialeSansVille] as $f) {
            ModuleFiliale::query()->create(['filiale_id' => $f->getKey(), 'module' => 'suivi', 'actif' => true]);
        }

        $dirigeant = $this->dirigeantAvecPerimetre($filialeAvecVille, $filialeSansVille);

        $reponse = $this->requeteDirigeant($dirigeant)->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertOk();
        $corps = $reponse->json();
        $villes = [];
        foreach ($corps['par_filiale'] as $ligne) {
            $villes[$ligne['filiale']['id']] = $ligne['ville'];
        }
        $this->assertSame('Abidjan', $villes[$filialeAvecVille->getKey()]);
        $this->assertNull($villes[$filialeSansVille->getKey()]);
    }

    /**
     * pistes_par_statut (PAR FILIALE) : AGREGE TOUS LES COMMERCIAUX de la
     * filiale, quel que soit le porteur — a la difference de
     * TableauBordEquipeSuivi.pistes_par_statut, qui est scope a une equipe.
     */
    public function test_pistes_par_statut_par_filiale_agrege_tous_les_porteurs(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        $commercial1 = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $commercial2 = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $tiers = Tiers::factory()->for($filiale, 'filiale')->create();

        Piste::factory()->for($filiale, 'filiale')->for($tiers, 'tiers')->for($commercial1, 'porteur')->count(2)->create(['statut' => 'qualification']);
        Piste::factory()->for($filiale, 'filiale')->for($tiers, 'tiers')->for($commercial2, 'porteur')->create(['statut' => 'qualification']);
        Piste::factory()->for($filiale, 'filiale')->for($tiers, 'tiers')->for($commercial2, 'porteur')->create(['statut' => 'gagnee']);
        // Piste ARCHIVEE : exclue (RG-22).
        Piste::factory()->for($filiale, 'filiale')->for($tiers, 'tiers')->for($commercial1, 'porteur')->create(['statut' => 'negociation', 'archive' => true]);

        $dirigeant = $this->dirigeantAvecPerimetre($filiale);

        $reponse = $this->requeteDirigeant($dirigeant)->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertOk();
        $parStatut = array_column($reponse->json('par_filiale.0.pistes_par_statut'), 'nombre', 'statut');
        ksort($parStatut);
        $this->assertSame(['gagnee' => 1, 'qualification' => 3], $parStatut);
    }

    /**
     * evolution_mensuelle (PAR FILIALE) : SCOPEE A LA SEULE FILIALE, UNE
     * SEULE requete groupee SUPPLEMENTAIRE POUR TOUTES LES FILIALES DU
     * PERIMETRE (jamais une requete par filiale).
     */
    public function test_evolution_mensuelle_par_filiale_est_scopee_a_chaque_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        foreach ([$filialeA, $filialeB] as $f) {
            ModuleFiliale::query()->create(['filiale_id' => $f->getKey(), 'module' => 'suivi', 'actif' => true]);
        }

        Devis::factory()->for($filialeA, 'filiale')->emis()->create(['total_ht' => 2_000_000]);
        Devis::factory()->for($filialeB, 'filiale')->emis()->create(['total_ht' => 9_000_000]);
        Devis::factory()->for($filialeB, 'filiale')->emis()->create(['total_ht' => 1_000_000]);
        // ADDENDUM (mission BI dirigeant_groupe, 15/10/2026) — 'devis_acceptes_montant',
        // SYMETRIQUE de 'devis_emis_montant' : UN devis ACCEPTE par filiale,
        // SCOPE EXACTEMENT comme 'devis_emis_montant' ci-dessus. date_emission
        // DECALEE DE DEUX MOIS (groupe par date_acceptation, PAS par
        // date_emission) : NE DOIT PAS modifier le devis_emis/devis_emis_montant
        // DEJA VERIFIES DU MOIS COURANT ci-dessous.
        Devis::factory()->for($filialeA, 'filiale')->emis()->create([
            'date_emission' => now()->subMonths(2)->toDateString(), 'statut' => 'accepte',
            'date_acceptation' => now()->toDateString(), 'total_ht' => 500_000,
        ]);
        Devis::factory()->for($filialeB, 'filiale')->emis()->create([
            'date_emission' => now()->subMonths(2)->toDateString(), 'statut' => 'accepte',
            'date_acceptation' => now()->toDateString(), 'total_ht' => 4_000_000,
        ]);

        $dirigeant = $this->dirigeantAvecPerimetre($filialeA, $filialeB);

        $reponse = $this->requeteDirigeant($dirigeant)->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertOk();
        $corps = $reponse->json();
        $lignes = [];
        foreach ($corps['par_filiale'] as $ligne) {
            $lignes[$ligne['filiale']['id']] = $ligne;
        }

        $this->assertCount(6, $lignes[$filialeA->getKey()]['evolution_mensuelle']);
        $moisCourantA = end($lignes[$filialeA->getKey()]['evolution_mensuelle']);
        $moisCourantB = end($lignes[$filialeB->getKey()]['evolution_mensuelle']);

        $this->assertSame(1, $moisCourantA['devis_emis']);
        $this->assertSame(2_000_000, $moisCourantA['devis_emis_montant']);
        $this->assertSame(2, $moisCourantB['devis_emis']);
        $this->assertSame(10_000_000, $moisCourantB['devis_emis_montant']);
        $this->assertSame(1, $moisCourantA['devis_acceptes']);
        $this->assertSame(500_000, $moisCourantA['devis_acceptes_montant']);
        $this->assertSame(1, $moisCourantB['devis_acceptes']);
        $this->assertSame(4_000_000, $moisCourantB['devis_acceptes_montant']);
    }

    /**
     * meilleur_commercial : argmax de taux_transformation PARMI LES
     * COMMERCIAUX DE LA FILIALE, UN SEUL APPEL A parPorteur() POUR TOUT LE
     * PERIMETRE.
     */
    public function test_meilleur_commercial_est_largmax_du_taux_de_transformation(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        $tiers = Tiers::factory()->for($filiale, 'filiale')->create();

        // Bon : 1 piste, devis emis ET accepte -> taux 100 %.
        $bon = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $bon->assignRole('commercial');
        $pisteBon = Piste::factory()->for($filiale, 'filiale')->for($tiers, 'tiers')->for($bon, 'porteur')->create();
        Devis::factory()->for($filiale, 'filiale')->for($pisteBon, 'piste')->emis()->create(['statut' => 'accepte', 'date_acceptation' => now()->toDateString()]);

        // Moins bon : 1 devis emis, jamais accepte -> taux 0 %.
        $moinsBon = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $moinsBon->assignRole('commercial');
        $pisteMoinsBon = Piste::factory()->for($filiale, 'filiale')->for($tiers, 'tiers')->for($moinsBon, 'porteur')->create();
        Devis::factory()->for($filiale, 'filiale')->for($pisteMoinsBon, 'piste')->emis()->create();

        $dirigeant = $this->dirigeantAvecPerimetre($filiale);

        $reponse = $this->requeteDirigeant($dirigeant)->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertOk();
        $reponse->assertJsonPath('par_filiale.0.meilleur_commercial.commercial.id', $bon->getKey());
        $reponse->assertJsonPath('par_filiale.0.meilleur_commercial.taux_transformation.valeur', '1.0000');
    }

    public function test_meilleur_commercial_est_null_sans_commercial_ni_sans_taux_defini(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeSansCommercial = Filiale::factory()->for($groupe)->create();
        $filialeCommercialSansDevis = Filiale::factory()->for($groupe)->create();
        foreach ([$filialeSansCommercial, $filialeCommercialSansDevis] as $f) {
            ModuleFiliale::query()->create(['filiale_id' => $f->getKey(), 'module' => 'suivi', 'actif' => true]);
        }

        $commercialSansDevis = Utilisateur::factory()->create(['filiale_id' => $filialeCommercialSansDevis->getKey()]);
        $commercialSansDevis->assignRole('commercial');

        $dirigeant = $this->dirigeantAvecPerimetre($filialeSansCommercial, $filialeCommercialSansDevis);

        $reponse = $this->requeteDirigeant($dirigeant)->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertOk();
        $corps = $reponse->json();
        $meilleurs = [];
        foreach ($corps['par_filiale'] as $ligne) {
            $meilleurs[$ligne['filiale']['id']] = $ligne['meilleur_commercial'];
        }
        $this->assertNull($meilleurs[$filialeSansCommercial->getKey()]);
        $this->assertNull($meilleurs[$filialeCommercialSansDevis->getKey()]);
    }

    /**
     * situation : AUCUN DEVIS EMIS SUR TOUT LE PERIMETRE -> moyenne groupe
     * INDEFINIE, jugement SUR r SEUL (actions_en_retard / max(pistes, 1)).
     */
    public function test_situation_sans_aucun_devis_sur_le_perimetre_juge_sur_r_seul(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeAttention = Filiale::factory()->for($groupe)->create();
        $filialeVigilance = Filiale::factory()->for($groupe)->create();
        $filialeNormale = Filiale::factory()->for($groupe)->create();
        foreach ([$filialeAttention, $filialeVigilance, $filialeNormale] as $f) {
            ModuleFiliale::query()->create(['filiale_id' => $f->getKey(), 'module' => 'suivi', 'actif' => true]);
        }

        // r = 1/4 = 0,25 -> attention.
        $this->creerPistesEtActionsEnRetard($filialeAttention, 4, 1);
        // r = 1/10 = 0,10 -> vigilance.
        $this->creerPistesEtActionsEnRetard($filialeVigilance, 10, 1);
        // r = 0/5 = 0 -> normal.
        $this->creerPistesEtActionsEnRetard($filialeNormale, 5, 0);

        $dirigeant = $this->dirigeantAvecPerimetre($filialeAttention, $filialeVigilance, $filialeNormale);

        $reponse = $this->requeteDirigeant($dirigeant)->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertOk();
        $corps = $reponse->json();
        $situations = [];
        foreach ($corps['par_filiale'] as $ligne) {
            $situations[$ligne['filiale']['id']] = $ligne['situation'];
        }
        $this->assertSame('attention', $situations[$filialeAttention->getKey()]);
        $this->assertSame('vigilance', $situations[$filialeVigilance->getKey()]);
        $this->assertSame('normal', $situations[$filialeNormale->getKey()]);
    }

    /**
     * situation : moyenne du perimetre DEFINIE (m = 70 %) : compare chaque
     * filiale a m, et une filiale sans aucun devis (t indefini) est
     * TOUJOURS 'attention'.
     */
    public function test_situation_avec_moyenne_de_perimetre_definie(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeVigilance = Filiale::factory()->for($groupe)->create();
        $filialeNormale = Filiale::factory()->for($groupe)->create();
        $filialeSansDevis = Filiale::factory()->for($groupe)->create();
        foreach ([$filialeVigilance, $filialeNormale, $filialeSansDevis] as $f) {
            ModuleFiliale::query()->create(['filiale_id' => $f->getKey(), 'module' => 'suivi', 'actif' => true]);
        }

        // t = 50 % (5 acceptes / 10 emis).
        Devis::factory()->for($filialeVigilance, 'filiale')->emis()->count(5)->create(['statut' => 'accepte', 'date_acceptation' => now()->toDateString()]);
        Devis::factory()->for($filialeVigilance, 'filiale')->emis()->count(5)->create();

        // t = 90 % (9 acceptes / 10 emis).
        Devis::factory()->for($filialeNormale, 'filiale')->emis()->count(9)->create(['statut' => 'accepte', 'date_acceptation' => now()->toDateString()]);
        Devis::factory()->for($filialeNormale, 'filiale')->emis()->count(1)->create();

        // Moyenne groupe : (5+9)/(10+10) = 70 %.
        // filialeVigilance : t=50% < m=70% -> vigilance (t >= 0,7*m=49%).
        // filialeNormale   : t=90% >= m=70% -> normal.
        // filialeSansDevis : t indefini -> attention.

        $dirigeant = $this->dirigeantAvecPerimetre($filialeVigilance, $filialeNormale, $filialeSansDevis);

        $reponse = $this->requeteDirigeant($dirigeant)->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertOk();
        $corps = $reponse->json();
        $situations = [];
        foreach ($corps['par_filiale'] as $ligne) {
            $situations[$ligne['filiale']['id']] = $ligne['situation'];
        }
        $this->assertSame('vigilance', $situations[$filialeVigilance->getKey()]);
        $this->assertSame('normal', $situations[$filialeNormale->getKey()]);
        $this->assertSame('attention', $situations[$filialeSansDevis->getKey()]);
    }

    /**
     * situation : r >= 0,25 FORCE 'attention' MEME AVEC UN BON TAUX (OU
     * EGAL A LA MOYENNE, puisque seule filiale du perimetre).
     */
    public function test_situation_actions_en_retard_force_attention_malgre_bon_taux(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        // t = 100 % (seule filiale du perimetre -> m = t = 100 %).
        Devis::factory()->for($filiale, 'filiale')->emis()->count(4)->create(['statut' => 'accepte', 'date_acceptation' => now()->toDateString()]);

        $commercial = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $tiers = Tiers::factory()->for($filiale, 'filiale')->create();
        Piste::factory()->for($filiale, 'filiale')->for($tiers, 'tiers')->for($commercial, 'porteur')->count(2)->create();
        ActionSuivi::factory()->for($filiale, 'filiale')->create(['responsable_id' => $commercial->getKey(), 'statut' => 'a_faire', 'echeance' => now()->subDay()->toDateString()]);
        // r = 1/2 = 0,50 >= 0,25 -> attention, malgre t=100%=m.

        $dirigeant = $this->dirigeantAvecPerimetre($filiale);

        $reponse = $this->requeteDirigeant($dirigeant)->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertOk();
        $reponse->assertJsonPath('par_filiale.0.situation', 'attention');
    }

    /**
     * points_attention : TROIS SIGNAUX PAR ORDRE DE PRIORITE (actions en
     * retard, piste dormante, devis en validation), BORNE A TROIS.
     */
    public function test_points_attention_trois_signaux_par_ordre_de_priorite(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        $tiers = Tiers::factory()->for($filiale, 'filiale')->create();
        $commercialEnRetard = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey(), 'nom' => 'Salif', 'prenom' => 'Bamba']);
        $autreCommercial = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);

        // Signal 1 : actions en retard, argmax = Bamba Salif (3 contre 1).
        ActionSuivi::factory()->for($filiale, 'filiale')->count(3)->create(['responsable_id' => $commercialEnRetard->getKey(), 'statut' => 'a_faire', 'echeance' => now()->subDay()->toDateString()]);
        ActionSuivi::factory()->for($filiale, 'filiale')->create(['responsable_id' => $autreCommercial->getKey(), 'statut' => 'a_faire', 'echeance' => now()->subDay()->toDateString()]);

        // Signal 2 : piste dormante, derniere activite il y a 90 jours.
        $pisteDormante = Piste::factory()->for($filiale, 'filiale')->for($tiers, 'tiers')->for($commercialEnRetard, 'porteur')->create(['statut' => 'en_cours', 'intitule' => 'Extension reseau']);
        Activite::factory()->for($filiale, 'filiale')->for($tiers, 'tiers')->create(['piste_id' => $pisteDormante->getKey(), 'date_heure' => now()->subDays(90)]);

        // Signal 3 : devis en validation depuis 20 jours.
        $pisteEnValidation = Piste::factory()->for($filiale, 'filiale')->for($tiers, 'tiers')->for($commercialEnRetard, 'porteur')->create(['intitule' => 'Centre de contacts']);
        $devisEnValidation = Devis::factory()->for($filiale, 'filiale')->for($pisteEnValidation, 'piste')->create(['statut' => 'en_validation']);
        $devisEnValidation->forceFill(['created_at' => now()->subDays(20)])->save();

        $dirigeant = $this->dirigeantAvecPerimetre($filiale);

        $reponse = $this->requeteDirigeant($dirigeant)->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertOk();
        $points = $reponse->json('par_filiale.0.points_attention');
        $this->assertCount(3, $points);
        $this->assertStringContainsString('4 actions en retard, dont 3 chez Bamba Salif', $points[0]['libelle']);
        $this->assertStringContainsString('Piste dormante : Extension reseau', $points[1]['libelle']);
        $this->assertStringContainsString('il y a 90 jours', $points[1]['libelle']);
        $this->assertStringContainsString('Centre de contacts : devis en validation depuis 20 jours', $points[2]['libelle']);
    }

    /**
     * ET-P03 — LES SEPT SOURCES AJOUTEES A LigneConsolidationSuivi sont
     * CHACUNE UNE SEULE requete groupee SUR TOUT LE PERIMETRE : le nombre
     * total de requetes HTTP ne doit PAS croitre avec le volume de donnees
     * d'UNE filiale (5 pistes/commerciaux/actions vs 50), MEME PATRON que
     * les tests ET-P03 deja existants de /commercial et /equipe.
     */
    public function test_et_p03_nombre_de_requetes_constant_quel_que_soit_le_volume(): void
    {
        $groupe = Groupe::factory()->create();
        $filialePetite = Filiale::factory()->for($groupe)->create();
        $filialeGrande = Filiale::factory()->for($groupe)->create();
        foreach ([$filialePetite, $filialeGrande] as $f) {
            ModuleFiliale::query()->create(['filiale_id' => $f->getKey(), 'module' => 'suivi', 'actif' => true]);
        }

        $this->peuplerFilialePourEtP03($filialePetite, 1, 5);
        $this->peuplerFilialePourEtP03($filialeGrande, 10, 50);

        $dirigeantPetit = $this->dirigeantAvecPerimetre($filialePetite);
        $dirigeantGrand = $this->dirigeantAvecPerimetre($filialeGrande);

        // CHAUFFE HORS MESURE : le cache de permissions spatie se remplit a
        // la PREMIERE verification de role du processus (meme patron que
        // test_commercial_nombre_de_requetes_identique_entre_petit_et_grand_volume()
        // dans TableauxDeBordSuiviHttpTest.php). Sans elle, la mesure
        // compterait cette asymetrie de cache et non un N+1.
        $this->requeteDirigeant($dirigeantPetit)->getJson('/api/v1/suivi/tableaux-de-bord/groupe')->assertOk();
        $this->requeteDirigeant($dirigeantGrand)->getJson('/api/v1/suivi/tableaux-de-bord/groupe')->assertOk();

        $requetesPetites = $this->requetesSqlDe(function () use ($dirigeantPetit): void {
            $this->requeteDirigeant($dirigeantPetit)->getJson('/api/v1/suivi/tableaux-de-bord/groupe')->assertOk();
        });
        $requetesGrandes = $this->requetesSqlDe(function () use ($dirigeantGrand): void {
            $this->requeteDirigeant($dirigeantGrand)->getJson('/api/v1/suivi/tableaux-de-bord/groupe')->assertOk();
        });

        $this->assertSame(
            count($requetesPetites),
            count($requetesGrandes),
            'ET-P03 : 1 commercial/5 pistes -> '.count($requetesPetites).' requetes, 10 commerciaux/50 pistes -> '.count($requetesGrandes).' requetes'
        );
    }

    public function test_points_attention_vide_quand_aucun_signal(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        $dirigeant = $this->dirigeantAvecPerimetre($filiale);

        $reponse = $this->requeteDirigeant($dirigeant)->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertOk();
        $reponse->assertJsonCount(0, 'par_filiale.0.points_attention');
    }

    // ==================================================================
    // ADDENDUM (mission BI dirigeant_groupe, 15/10/2026, decision
    // utilisateur explicite, docs/decisions.md) — CHAMP RACINE
    // 'pistes_a_fort_enjeu' : GENERALISATION DE
    // TableauBordEquipeSuivi.pistes_a_fort_enjeu (14/10/2026) AU PERIMETRE
    // EFFECTIF ENTIER DE LA CONSOLIDATION GROUPE.
    // ==================================================================

    /**
     * La liste est FUSIONNEE PUIS RETRIEE SUR TOUT LE PERIMETRE, PAS CINQ
     * PISTES PAR FILIALE CONCATENEES : une piste de la filiale B (9M) doit
     * S'INTERCALER a son rang parmi celles de la filiale A, et la piste la
     * plus FAIBLE de A (2M) doit etre EVINCEE par cette fusion globale.
     * Une piste ARCHIVEE, meme a tres fort montant, est EXCLUE.
     */
    public function test_pistes_a_fort_enjeu_groupe_fusionne_et_retrie_sur_tout_le_perimetre(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        foreach ([$filialeA, $filialeB] as $f) {
            ModuleFiliale::query()->create(['filiale_id' => $f->getKey(), 'module' => 'suivi', 'actif' => true]);
        }

        $tiersA = Tiers::factory()->for($filialeA, 'filiale')->create();
        $commercialA = Utilisateur::factory()->create(['filiale_id' => $filialeA->getKey()]);
        $commercialA->assignRole('commercial');

        foreach ([10_000_000, 8_000_000, 6_000_000, 4_000_000, 2_000_000] as $montant) {
            $piste = Piste::factory()->for($filialeA, 'filiale')->for($tiersA, 'tiers')->for($commercialA, 'porteur')
                ->create(['intitule' => 'Piste A '.$montant]);
            Devis::factory()->for($filialeA, 'filiale')->for($piste, 'piste')->emis()->create(['total_ht' => $montant]);
        }

        // ARCHIVEE, montant tres eleve : DOIT ETRE EXCLUE malgre son montant.
        $pisteArchivee = Piste::factory()->for($filialeA, 'filiale')->for($tiersA, 'tiers')->for($commercialA, 'porteur')
            ->create(['intitule' => 'Piste archivee', 'archive' => true]);
        Devis::factory()->for($filialeA, 'filiale')->for($pisteArchivee, 'piste')->emis()->create(['total_ht' => 99_000_000]);

        $tiersB = Tiers::factory()->for($filialeB, 'filiale')->create();
        $commercialB = Utilisateur::factory()->create(['filiale_id' => $filialeB->getKey()]);
        $commercialB->assignRole('commercial');
        $pisteB = Piste::factory()->for($filialeB, 'filiale')->for($tiersB, 'tiers')->for($commercialB, 'porteur')
            ->create(['intitule' => 'Piste B 9M']);
        Devis::factory()->for($filialeB, 'filiale')->for($pisteB, 'piste')->emis()->create(['total_ht' => 9_000_000]);

        $dirigeant = $this->dirigeantAvecPerimetre($filialeA, $filialeB);

        $reponse = $this->requeteDirigeant($dirigeant)->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertOk();
        $liste = $reponse->json('pistes_a_fort_enjeu');

        $this->assertCount(5, $liste);
        $this->assertSame(
            [10_000_000, 9_000_000, 8_000_000, 6_000_000, 4_000_000],
            array_column($liste, 'montant_devis_courant')
        );
        // La piste de B S'INTERCALE AU BON RANG (deuxieme) : PREUVE QUE CE
        // N'EST PAS UNE CONCATENATION DE CINQ PISTES PAR FILIALE.
        $this->assertSame('Piste B 9M', $liste[1]['intitule']);
        // Le montant le plus FAIBLE de A (2M) est EVINCE par la fusion
        // globale ; la piste archivee (99M) n'apparait nulle part.
        $this->assertNotContains(2_000_000, array_column($liste, 'montant_devis_courant'));
        $this->assertNotContains('Piste archivee', array_column($liste, 'intitule'));
    }

    public function test_pistes_a_fort_enjeu_groupe_vide_quand_perimetre_sans_piste(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        $dirigeant = $this->dirigeantAvecPerimetre($filiale);

        $reponse = $this->requeteDirigeant($dirigeant)->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertOk();
        $reponse->assertJsonCount(0, 'pistes_a_fort_enjeu');
    }

    private function dirigeantAvecPerimetre(Filiale ...$filiales): Utilisateur
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        foreach ($filiales as $filiale) {
            PerimetreSupervision::query()->create([
                'utilisateur_id' => $dirigeant->getKey(),
                'filiale_id' => $filiale->getKey(),
                'attribue_par' => $admin->getKey(),
                'attribue_at' => now(),
            ]);
        }

        return $dirigeant;
    }

    private function requeteDirigeant(Utilisateur $dirigeant): static
    {
        // Le garde 'sanctum' memoise l'utilisateur resolu par INSTANCE de
        // garde entre deux appels HTTP d'un MEME test (meme mecanisme que
        // tests/Feature/Core/Http/OrganisationHttpTest.php) : sans ce
        // forgetGuards(), un test qui appelle deux dirigeants differents
        // dans la MEME methode verrait le second reutiliser l'utilisateur
        // (et les requetes d'authentification deja executees) du premier.
        Auth::forgetGuards();

        $jeton = $dirigeant->createToken('api')->plainTextToken;

        return $this->withHeader('Authorization', 'Bearer '.$jeton);
    }

    private function creerPistesEtActionsEnRetard(Filiale $filiale, int $nombrePistes, int $nombreActionsEnRetard): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $tiers = Tiers::factory()->for($filiale, 'filiale')->create();

        Piste::factory()->for($filiale, 'filiale')->for($tiers, 'tiers')->for($commercial, 'porteur')->count($nombrePistes)->create();

        if ($nombreActionsEnRetard > 0) {
            ActionSuivi::factory()->for($filiale, 'filiale')->count($nombreActionsEnRetard)->create([
                'responsable_id' => $commercial->getKey(), 'statut' => 'a_faire', 'echeance' => now()->subDay()->toDateString(),
            ]);
        }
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

    private function peuplerFilialePourEtP03(Filiale $filiale, int $nombreCommerciaux, int $nombrePistes): void
    {
        $tiers = Tiers::factory()->for($filiale, 'filiale')->create();
        $dg = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $dg->assignRole('dg_filiale');

        for ($i = 0; $i < $nombreCommerciaux; $i++) {
            $commercial = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
            $commercial->assignRole('commercial');

            $pistesDuCommercial = (int) ceil($nombrePistes / max($nombreCommerciaux, 1));
            $pistes = Piste::factory()->for($filiale, 'filiale')->for($tiers, 'tiers')->for($commercial, 'porteur')->count($pistesDuCommercial)->create(['statut' => 'en_cours']);

            foreach ($pistes as $piste) {
                Devis::factory()->for($filiale, 'filiale')->for($piste, 'piste')->emis()->create();
            }

            ActionSuivi::factory()->for($filiale, 'filiale')->create([
                'responsable_id' => $commercial->getKey(), 'statut' => 'a_faire', 'echeance' => now()->subDay()->toDateString(),
            ]);
        }
    }
}
