<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\AffectationCompte;
use Modules\Suivi\Models\SolutionExistante;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Mission dev-backend (2026-10-07) — GET /suivi/tiers/{id}/environnement,
 * API-L3 tag Environnement. suivi_solution_existante etait deja migree
 * (AMB-L3-02) mais sans route : ce test couvre la couche HTTP ajoutee
 * (controleur, Policy, Resource, route), PAS le modele ni la Policy
 * eux-memes (deja livres, non modifies dans leur logique).
 *
 * Preuves exigees par la mission : cloisonnement par filiale (aucune fuite
 * inter-filiale) et bonne Policy appliquee (SolutionExistantePolicy,
 * MEME regime que SpectrePolicy sur le tiers).
 */
class SolutionExistanteHttpTest extends TestCase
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

        $this->activerModuleSuivi($this->filialeA);
        $this->activerModuleSuivi($this->filialeB);
    }

    private function activerModuleSuivi(Filiale $filiale): void
    {
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);
    }

    private function jeton(Utilisateur $utilisateur): string
    {
        return $utilisateur->createToken('api')->plainTextToken;
    }

    /**
     * Illuminate\Auth\RequestGuard memoise le PREMIER utilisateur resolu
     * pour la duree de vie du garde (convention deja etablie par
     * SpectreCouvertureActionsHttpTest, TiersHttpTest...).
     */
    private function requeteAvec(Utilisateur $utilisateur): static
    {
        Auth::forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$this->jeton($utilisateur));
    }

    // -----------------------------------------------------------------
    // 404 sur module inactif, JAMAIS 403 (RGL1-02, CA-18).
    // -----------------------------------------------------------------

    public function test_module_suivi_inactif_rend_404_jamais_403(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        // Aucune ligne core_module_filiale : vaut inactive.
        $tiers = Tiers::factory()->create(['filiale_id' => $filiale->getKey()]);
        $utilisateur = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $utilisateur->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($utilisateur)->getJson('/api/v1/suivi/tiers/'.$tiers->getKey().'/environnement');

        $reponse->assertStatus(404);
    }

    // -----------------------------------------------------------------
    // Cloisonnement par filiale : le Global Scope de Tiers rend un tiers
    // d'une autre filiale INVISIBLE, findOrFail echoue avant meme la
    // Policy -- jamais une fuite de donnee inter-filiale.
    // -----------------------------------------------------------------

    public function test_cloisonnement_par_filiale_sur_l_environnement_du_tiers(): void
    {
        $tiersB = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        SolutionExistante::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'tiers_id' => $tiersB->getKey(),
        ]);

        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->getJson('/api/v1/suivi/tiers/'.$tiersB->getKey().'/environnement');

        $reponse->assertStatus(404);
    }

    public function test_la_liste_ne_rend_que_les_solutions_du_tiers_demande_sans_champ_de_cloisonnement(): void
    {
        $tiersA = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $categorieA = CategorieSolution::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        SolutionExistante::factory()->count(2)->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiersA->getKey(),
            'categorie_solution_id' => $categorieA->getKey(),
        ]);

        $tiersB = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $categorieB = CategorieSolution::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        SolutionExistante::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'tiers_id' => $tiersB->getKey(),
            'categorie_solution_id' => $categorieB->getKey(),
        ]);

        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->getJson('/api/v1/suivi/tiers/'.$tiersA->getKey().'/environnement');

        $reponse->assertOk();
        $this->assertCount(2, $reponse->json('data'));
        foreach ($reponse->json('data') as $ligne) {
            $this->assertArrayNotHasKey('filiale_id', $ligne);
            $this->assertArrayNotHasKey('tiers_id', $ligne);
        }
    }

    // -----------------------------------------------------------------
    // Bonne Policy appliquee : SolutionExistantePolicy::view, MEME regime
    // que SpectrePolicy::view (detention du compte OU piste active chez ce
    // tiers pour un commercial).
    // -----------------------------------------------------------------

    public function test_un_commercial_sans_compte_ni_piste_sur_ce_tiers_recoit_403(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        SolutionExistante::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
        ]);

        // Le commercial existe bien DANS LA MEME FILIALE (le tiers lui est
        // donc VISIBLE par le Global Scope) mais ne detient aucun compte ni
        // piste sur ce tiers precis : SolutionExistantePolicy::view refuse.
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');

        $reponse = $this->requeteAvec($commercial)->getJson('/api/v1/suivi/tiers/'.$tiers->getKey().'/environnement');

        $reponse->assertStatus(403);
    }

    public function test_un_commercial_titulaire_du_compte_voit_l_environnement(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $categorie = CategorieSolution::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        SolutionExistante::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'categorie_solution_id' => $categorie->getKey(),
            'detail' => 'Suite bureautique concurrente',
            'date_acquisition' => '2024-03-15',
            'fournisseur' => 'Fournisseur Historique SA',
        ]);

        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');

        AffectationCompte::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'commercial_id' => $commercial->getKey(),
            'statut' => 'affectee',
        ]);

        $reponse = $this->requeteAvec($commercial)->getJson('/api/v1/suivi/tiers/'.$tiers->getKey().'/environnement');

        $reponse->assertOk();
        $donnees = $reponse->json('data');
        $this->assertCount(1, $donnees);
        $this->assertSame('Suite bureautique concurrente', $donnees[0]['detail']);
        $this->assertSame('2024-03-15', $donnees[0]['date_acquisition']);
        $this->assertSame('Fournisseur Historique SA', $donnees[0]['fournisseur']);
        $this->assertSame($categorie->getKey(), $donnees[0]['categorie_solution']['id']);
        $this->assertArrayNotHasKey('tiers_id', $donnees[0]);
        $this->assertArrayNotHasKey('filiale_id', $donnees[0]);
        $this->assertArrayNotHasKey('created_by', $donnees[0]);
        $this->assertArrayNotHasKey('updated_by', $donnees[0]);
    }

    // -----------------------------------------------------------------
    // AUCUN PATCH/DELETE n'est publie (mission ulterieure separee) : seule
    // la creation (POST) a ete ajoutee a cote de la lecture (GET).
    // -----------------------------------------------------------------

    public function test_aucune_route_de_modification_ou_de_suppression_sur_l_environnement(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $chemin = '/api/v1/suivi/tiers/'.$tiers->getKey().'/environnement';

        $this->assertContains($this->requeteAvec($dgA)->patchJson($chemin, [])->status(), [404, 405]);
        $this->assertContains($this->requeteAvec($dgA)->deleteJson($chemin)->status(), [404, 405]);
    }

    // -----------------------------------------------------------------
    // POST /suivi/tiers/{id}/environnement — mission dev-backend du
    // 07/10/2026 (bouton « Ajouter une solution »). categorie_solution_id
    // requis, cloisonnement identique a categories_solution_ids.*
    // d'EcriturePiste, tiers_id deduit du chemin, double garde Policy.
    // -----------------------------------------------------------------

    public function test_la_creation_persiste_la_ligne_et_rend_201(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $categorie = CategorieSolution::factory()->create(['filiale_id' => $this->filialeA->getKey()]);

        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');

        AffectationCompte::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'commercial_id' => $commercial->getKey(),
            'statut' => 'affectee',
        ]);

        $reponse = $this->requeteAvec($commercial)->postJson(
            '/api/v1/suivi/tiers/'.$tiers->getKey().'/environnement',
            [
                'categorie_solution_id' => $categorie->getKey(),
                'detail' => 'Suite bureautique concurrente',
                'date_acquisition' => '2024-03-15',
                'fournisseur' => 'Fournisseur Historique SA',
            ]
        );

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('detail', 'Suite bureautique concurrente');
        $reponse->assertJsonPath('date_acquisition', '2024-03-15');
        $reponse->assertJsonPath('fournisseur', 'Fournisseur Historique SA');
        $reponse->assertJsonPath('categorie_solution.id', $categorie->getKey());
        $reponse->assertJsonMissingPath('tiers_id');
        $reponse->assertJsonMissingPath('filiale_id');

        $this->assertDatabaseHas('suivi_solution_existante', [
            'tiers_id' => $tiers->getKey(),
            'filiale_id' => $this->filialeA->getKey(),
            'categorie_solution_id' => $categorie->getKey(),
            'detail' => 'Suite bureautique concurrente',
            'fournisseur' => 'Fournisseur Historique SA',
        ]);
    }

    public function test_la_creation_sans_champs_facultatifs_reussit(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $categorie = CategorieSolution::factory()->create(['filiale_id' => $this->filialeA->getKey()]);

        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->postJson(
            '/api/v1/suivi/tiers/'.$tiers->getKey().'/environnement',
            ['categorie_solution_id' => $categorie->getKey()]
        );

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('detail', null);
        $reponse->assertJsonPath('date_acquisition', null);
        $reponse->assertJsonPath('fournisseur', null);
    }

    public function test_plusieurs_lignes_peuvent_porter_la_meme_categorie_pour_le_meme_tiers(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $categorie = CategorieSolution::factory()->create(['filiale_id' => $this->filialeA->getKey()]);

        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $chemin = '/api/v1/suivi/tiers/'.$tiers->getKey().'/environnement';
        $corps = ['categorie_solution_id' => $categorie->getKey()];

        $this->requeteAvec($dgA)->postJson($chemin, $corps)->assertStatus(201);
        $this->requeteAvec($dgA)->postJson($chemin, $corps)->assertStatus(201);

        $this->assertDatabaseCount('suivi_solution_existante', 2);
    }

    public function test_categorie_hors_filiale_est_refusee_en_422(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $categorieAutreFiliale = CategorieSolution::factory()->create(['filiale_id' => $this->filialeB->getKey()]);

        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->postJson(
            '/api/v1/suivi/tiers/'.$tiers->getKey().'/environnement',
            ['categorie_solution_id' => $categorieAutreFiliale->getKey()]
        );

        $reponse->assertStatus(422);
        $reponse->assertJsonValidationErrors('categorie_solution_id');
        $this->assertDatabaseCount('suivi_solution_existante', 0);
    }

    public function test_categorie_solution_id_absent_est_refuse_en_422(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->postJson(
            '/api/v1/suivi/tiers/'.$tiers->getKey().'/environnement',
            []
        );

        $reponse->assertStatus(422);
        $reponse->assertJsonValidationErrors('categorie_solution_id');
    }

    public function test_date_acquisition_mal_formee_est_refusee_en_422(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $categorie = CategorieSolution::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->postJson(
            '/api/v1/suivi/tiers/'.$tiers->getKey().'/environnement',
            ['categorie_solution_id' => $categorie->getKey(), 'date_acquisition' => '15/03/2024']
        );

        $reponse->assertStatus(422);
        $reponse->assertJsonValidationErrors('date_acquisition');
    }

    public function test_tiers_id_fourni_dans_le_corps_est_refuse_en_422(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $autreTiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $categorie = CategorieSolution::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->postJson(
            '/api/v1/suivi/tiers/'.$tiers->getKey().'/environnement',
            ['categorie_solution_id' => $categorie->getKey(), 'tiers_id' => $autreTiers->getKey()]
        );

        $reponse->assertStatus(422);
        $reponse->assertJsonValidationErrors('tiers_id');
    }

    // -----------------------------------------------------------------
    // Policy : SolutionExistantePolicy::create (role) ET ::view (tiers),
    // cas negatif par role — un commercial sans compte ni piste sur ce
    // tiers precis est refuse meme s'il porte un role habilite a creer.
    // -----------------------------------------------------------------

    public function test_un_commercial_sans_compte_ni_piste_sur_ce_tiers_ne_peut_pas_creer(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $categorie = CategorieSolution::factory()->create(['filiale_id' => $this->filialeA->getKey()]);

        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');

        $reponse = $this->requeteAvec($commercial)->postJson(
            '/api/v1/suivi/tiers/'.$tiers->getKey().'/environnement',
            ['categorie_solution_id' => $categorie->getKey()]
        );

        $reponse->assertStatus(403);
        $this->assertDatabaseCount('suivi_solution_existante', 0);
    }

    public function test_un_dirigeant_groupe_qui_voit_le_tiers_ne_peut_pas_creer(): void
    {
        // RG-06, RG-P01 : dirigeant_groupe est LECTURE SEULE sur le contenu
        // commercial. Il passe la premiere garde (view, via superviseFiliale)
        // mais SolutionExistantePolicy::create n'autorise pas son role.
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $categorie = CategorieSolution::factory()->create(['filiale_id' => $this->filialeA->getKey()]);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $this->filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $reponse = $this->requeteAvec($dirigeant)->postJson(
            '/api/v1/suivi/tiers/'.$tiers->getKey().'/environnement',
            ['categorie_solution_id' => $categorie->getKey()],
            ['X-Filiale-Id' => (string) $this->filialeA->getKey()]
        );

        $reponse->assertStatus(403);
        $this->assertDatabaseCount('suivi_solution_existante', 0);
    }

    // -----------------------------------------------------------------
    // par_page plafonne a 100 (regime par defaut de pagination du lot).
    // -----------------------------------------------------------------

    public function test_par_page_est_plafonne_a_100(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->getJson('/api/v1/suivi/tiers/'.$tiers->getKey().'/environnement?par_page=500');

        $reponse->assertOk();
        $reponse->assertJsonPath('meta.par_page', 100);
    }
}
