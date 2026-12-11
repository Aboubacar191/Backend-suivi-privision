<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\Article;
use Modules\Suivi\Services\CatalogueArticle;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Mission BACKEND-L4a — couche HTTP du catalogue d'articles : GET/POST
 * /suivi/articles, PATCH /suivi/articles/{id}, POST /suivi/articles/import.
 * API-L4, EF-11.x, RG-30, RG-31 (declencheurs non testes ici, hors
 * perimetre L4a), RG-22 (aucune route DELETE).
 *
 * Preuves exigees par la mission : cas nominal, refus de droit par role,
 * cloisonnement de filiale, pagination au-dela de 100, 404 sur module
 * inactif — pour chacune des quatre operations.
 */
class CatalogueArticlesHttpTest extends TestCase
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
     * Illuminate\Auth\RequestGuard memoise le PREMIER utilisateur resolu :
     * sans Auth::forgetGuards() avant chaque appel, un second utilisateur
     * authentifie DANS LE MEME test serait encore vu comme le precedent
     * (convention etablie par PortefeuillesHttpTest et consorts).
     */
    private function requeteAvec(Utilisateur $utilisateur, ?int $filialeContexte = null): static
    {
        Auth::forgetGuards();

        $requete = $this->withHeader('Authorization', 'Bearer '.$this->jeton($utilisateur));

        if ($filialeContexte !== null) {
            $requete = $requete->withHeader('X-Filiale-Id', (string) $filialeContexte);
        }

        return $requete;
    }

    private function categorie(Filiale $filiale): CategorieSolution
    {
        return CategorieSolution::factory()->for($filiale, 'filiale')->create();
    }

    // -----------------------------------------------------------------
    // GET /suivi/articles
    // -----------------------------------------------------------------

    public function test_get_articles_module_suivi_inactif_rend_404_jamais_403(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        // Aucune ligne core_module_filiale pour cette filiale : vaut inactive.
        $utilisateur = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $utilisateur->assignRole('commercial');

        $reponse = $this->requeteAvec($utilisateur)->getJson('/api/v1/suivi/articles');

        $reponse->assertStatus(404);
    }

    public function test_get_articles_cas_nominal_liste_paginee(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');

        Article::factory()->count(3)->create(['filiale_id' => $this->filialeA->getKey()]);

        $reponse = $this->requeteAvec($commercial)->getJson('/api/v1/suivi/articles');

        $reponse->assertOk();
        $reponse->assertJsonStructure(['data', 'meta' => ['page', 'par_page', 'total', 'total_pages']]);
        $this->assertCount(3, $reponse->json('data'));
        $this->assertSame(3, $reponse->json('meta.total'));
    }

    public function test_get_articles_cloisonnement_par_filiale(): void
    {
        Article::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        Article::factory()->count(2)->create(['filiale_id' => $this->filialeB->getKey()]);

        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->getJson('/api/v1/suivi/articles');

        $reponse->assertOk();
        $donnees = $reponse->json('data');
        $this->assertCount(1, $donnees);
        $this->assertSame(1, $reponse->json('meta.total'));
    }

    /**
     * ARCHI-L4 : « UN COMPTE admin_groupe SEUL OBTIENT UNE PAGE VIDE, et
     * c'est voulu » — nature Commerciale du Global Scope, PAS un refus de
     * droit (200, jamais 403).
     */
    public function test_get_articles_admin_groupe_seul_obtient_une_page_vide(): void
    {
        Article::factory()->count(2)->create(['filiale_id' => $this->filialeA->getKey()]);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $reponse = $this->requeteAvec($admin, $this->filialeA->getKey())->getJson('/api/v1/suivi/articles');

        $reponse->assertOk();
        $this->assertCount(0, $reponse->json('data'));
        $this->assertSame(0, $reponse->json('meta.total'));
    }

    public function test_get_articles_par_page_est_plafonne_a_100_et_non_rejete(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');

        $reponse = $this->requeteAvec($commercial)->getJson('/api/v1/suivi/articles?par_page=500');

        $reponse->assertOk();
        $reponse->assertJsonPath('meta.par_page', 100);
    }

    /**
     * ARCHI-L4 conventions.confidentialite_du_prix_de_revient — decidee
     * par le SERVEUR selon le role, jamais par le client.
     */
    public function test_get_articles_confidentialite_du_prix_de_revient(): void
    {
        Article::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'prix_revient' => 500000]);

        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');

        $reponseCommercial = $this->requeteAvec($commercial)->getJson('/api/v1/suivi/articles');
        $reponseCommercial->assertOk();
        $reponseCommercial->assertJsonMissingPath('data.0.prix_revient');

        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $reponseResponsable = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/articles');
        $reponseResponsable->assertOk();
        $reponseResponsable->assertJsonPath('data.0.prix_revient', 500000);
    }

    // -----------------------------------------------------------------
    // POST /suivi/articles
    // -----------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function corpsArticleValide(Filiale $filiale): array
    {
        return [
            'reference' => 'ART-'.uniqid(),
            'designation' => 'Licence annuelle',
            'type' => 'licence',
            'unite' => 'licence',
            'categorie_solution_id' => $this->categorie($filiale)->getKey(),
            'prix_ht' => 1500000,
            'taux_tva' => '18.00',
        ];
    }

    public function test_post_articles_module_suivi_inactif_rend_404_jamais_403(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        $responsable = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $reponse = $this->requeteAvec($responsable)->postJson('/api/v1/suivi/articles', [
            'reference' => 'ART-001',
            'designation' => 'Test',
            'type' => 'materiel',
            'unite' => 'piece',
            'categorie_solution_id' => 1,
            'prix_ht' => 1000,
            'taux_tva' => '18.00',
        ]);

        $reponse->assertStatus(404);
    }

    public function test_post_articles_cas_nominal_rend_un_article_avec_types_conformes(): void
    {
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $reponse = $this->requeteAvec($responsable)->postJson('/api/v1/suivi/articles', $this->corpsArticleValide($this->filialeA));

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('actif', true);
        $reponse->assertJsonPath('prix_ht', 1500000);
        $reponse->assertJsonPath('taux_tva', '18.00');
        $this->assertIsInt($reponse->json('prix_ht'));
        $this->assertIsString($reponse->json('taux_tva'));
        $reponse->assertJsonStructure(['prix_revient']);

        $this->assertDatabaseHas('suivi_article', [
            'id' => $reponse->json('id'),
            'filiale_id' => $this->filialeA->getKey(),
        ]);
    }

    public function test_post_articles_refuse_pour_un_commercial(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');

        $reponse = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/articles', $this->corpsArticleValide($this->filialeA));

        $reponse->assertStatus(403);
    }

    /**
     * RG-06 — aucune branche 'dirigeant_groupe' sur une ecriture.
     */
    public function test_post_articles_refuse_pour_un_dirigeant_groupe(): void
    {
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        $reponse = $this->requeteAvec($dirigeant, $this->filialeA->getKey())
            ->postJson('/api/v1/suivi/articles', $this->corpsArticleValide($this->filialeA));

        $reponse->assertStatus(403);
    }

    public function test_post_articles_filiale_id_envoye_rend_422_sans_code(): void
    {
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $corps = $this->corpsArticleValide($this->filialeA);
        $corps['filiale_id'] = $this->filialeB->getKey();

        $reponse = $this->requeteAvec($responsable)->postJson('/api/v1/suivi/articles', $corps);

        $reponse->assertStatus(422);
        $reponse->assertJsonMissingPath('code');
        $reponse->assertJsonValidationErrors(['filiale_id']);
    }

    public function test_post_articles_reference_dupliquee_nominal_rend_422_sans_code(): void
    {
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        Article::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'reference' => 'ART-DUP']);

        $corps = $this->corpsArticleValide($this->filialeA);
        $corps['reference'] = 'ART-DUP';

        $reponse = $this->requeteAvec($responsable)->postJson('/api/v1/suivi/articles', $corps);

        $reponse->assertStatus(422);
        $reponse->assertJsonMissingPath('code');
        $reponse->assertJsonValidationErrors(['reference']);
    }

    /**
     * ARB-L4-03 — le 409 n'est atteignable QUE par collision concurrente,
     * hors de toute verification prealable de la FormRequest : preuve
     * directe sur le SERVICE, producteur prescrit du code.
     */
    public function test_service_creer_rend_conflit_409_sur_collision_concurrente(): void
    {
        $filiale = $this->filialeA;
        $auteur = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $auteur->assignRole('responsable_commercial');

        Article::factory()->create(['filiale_id' => $filiale->getKey(), 'reference' => 'ART-CONC']);

        $service = App::make(CatalogueArticle::class);

        $this->expectException(ConflitDonnees::class);

        try {
            $service->creer([
                'reference' => 'ART-CONC',
                'designation' => 'Doublon concurrent',
                'type' => 'materiel',
                'unite' => 'piece',
                'categorie_solution_id' => $this->categorie($filiale)->getKey(),
                'prix_ht' => 1000,
                'taux_tva' => '18.00',
                'filiale_id' => $filiale->getKey(),
            ], $auteur);
        } catch (ConflitDonnees $exception) {
            $this->assertSame('article_reference_existante', $exception->codeMetier);

            throw $exception;
        }
    }

    // -----------------------------------------------------------------
    // PATCH /suivi/articles/{id}
    // -----------------------------------------------------------------

    public function test_patch_article_module_suivi_inactif_rend_404_jamais_403(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        $article = Article::factory()->create(['filiale_id' => $filiale->getKey()]);
        $responsable = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $reponse = $this->requeteAvec($responsable)
            ->patchJson('/api/v1/suivi/articles/'.$article->getKey(), ['designation' => 'Nouvelle designation']);

        $reponse->assertStatus(404);
    }

    public function test_patch_article_cas_nominal(): void
    {
        $article = Article::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'designation' => 'Ancienne']);
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $reponse = $this->requeteAvec($responsable)
            ->patchJson('/api/v1/suivi/articles/'.$article->getKey(), ['designation' => 'Nouvelle designation']);

        $reponse->assertOk();
        $reponse->assertJsonPath('designation', 'Nouvelle designation');
        $this->assertDatabaseHas('suivi_article', [
            'id' => $article->getKey(),
            'designation' => 'Nouvelle designation',
        ]);
    }

    public function test_patch_article_retrait_par_actif_false(): void
    {
        $article = Article::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'actif' => true]);
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $reponse = $this->requeteAvec($responsable)
            ->patchJson('/api/v1/suivi/articles/'.$article->getKey(), ['actif' => false]);

        $reponse->assertOk();
        $reponse->assertJsonPath('actif', false);
        $this->assertDatabaseHas('suivi_article', ['id' => $article->getKey(), 'actif' => false]);
    }

    public function test_patch_article_refuse_pour_un_commercial(): void
    {
        $article = Article::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');

        $reponse = $this->requeteAvec($commercial)
            ->patchJson('/api/v1/suivi/articles/'.$article->getKey(), ['designation' => 'X']);

        $reponse->assertStatus(403);
    }

    /**
     * Cloisonnement : un responsable de la filiale B ne peut pas modifier
     * un article de la filiale A — le Global Scope le rend invisible,
     * findOrFail() rend donc 404 (jamais un oracle inter-filiale).
     */
    public function test_patch_article_cloisonnement_par_filiale_rend_404(): void
    {
        $article = Article::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsableB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $responsableB->assignRole('responsable_commercial');

        $reponse = $this->requeteAvec($responsableB)
            ->patchJson('/api/v1/suivi/articles/'.$article->getKey(), ['designation' => 'X']);

        $reponse->assertStatus(404);
    }

    public function test_patch_article_corps_vide_rend_422_sans_code(): void
    {
        $article = Article::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $reponse = $this->requeteAvec($responsable)
            ->patchJson('/api/v1/suivi/articles/'.$article->getKey(), []);

        $reponse->assertStatus(422);
        $reponse->assertJsonMissingPath('code');
    }

    public function test_patch_article_prix_plancher_sur_etat_resultant_rend_422(): void
    {
        $article = Article::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'prix_ht' => 100000,
            'prix_plancher' => null,
        ]);
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        // N'envoie QUE prix_plancher : la coherence doit etre evaluee sur
        // l'etat RESULTANT (prix_ht EXISTANT = 100000), pas sur le seul corps.
        $reponse = $this->requeteAvec($responsable)
            ->patchJson('/api/v1/suivi/articles/'.$article->getKey(), ['prix_plancher' => 150000]);

        $reponse->assertStatus(422);
        $reponse->assertJsonMissingPath('code');
        $reponse->assertJsonValidationErrors(['prix_plancher']);
    }

    /**
     * Coherence sur l'etat RESULTANT (comme le test prix_plancher
     * ci-dessus) : l'article existant est ponctuel (recurrent=false,
     * periodicite=null) ; le corps NE fournit QUE recurrent=true, sans
     * periodicite. L'etat resultant est donc recurrent=true sans
     * periodicite : refuse.
     */
    public function test_patch_article_recurrent_sans_periodicite_sur_etat_resultant_rend_422(): void
    {
        $article = Article::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'recurrent' => false,
            'periodicite' => null,
        ]);
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $reponse = $this->requeteAvec($responsable)
            ->patchJson('/api/v1/suivi/articles/'.$article->getKey(), ['recurrent' => true]);

        $reponse->assertStatus(422);
        $reponse->assertJsonMissingPath('code');
        $reponse->assertJsonValidationErrors(['periodicite']);
    }

    /**
     * Symetrique du test precedent : l'article existant est recurrent
     * (recurrent=true, periodicite=mensuel) ; le corps NE fournit QUE
     * recurrent=false, sans toucher a periodicite. L'etat resultant est
     * donc recurrent=false avec periodicite non nulle (heritee) : refuse.
     */
    public function test_patch_article_ponctuel_avec_periodicite_sur_etat_resultant_rend_422(): void
    {
        $article = Article::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'recurrent' => true,
            'periodicite' => 'mensuel',
        ]);
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $reponse = $this->requeteAvec($responsable)
            ->patchJson('/api/v1/suivi/articles/'.$article->getKey(), ['recurrent' => false]);

        $reponse->assertStatus(422);
        $reponse->assertJsonMissingPath('code');
        $reponse->assertJsonValidationErrors(['periodicite']);
    }

    // -----------------------------------------------------------------
    // POST /suivi/articles/import
    // -----------------------------------------------------------------

    public function test_post_import_module_suivi_inactif_rend_404_jamais_403(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        $responsable = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $reponse = $this->requeteAvec($responsable)->postJson('/api/v1/suivi/articles/import', [
            'articles' => [],
        ]);

        $reponse->assertStatus(404);
    }

    public function test_post_import_cas_nominal_cree_les_articles_en_une_transaction(): void
    {
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');
        $categorie = $this->categorie($this->filialeA);

        $reponse = $this->requeteAvec($responsable)->postJson('/api/v1/suivi/articles/import', [
            'articles' => [
                [
                    'reference' => 'IMP-001',
                    'designation' => 'Article importe 1',
                    'type' => 'materiel',
                    'unite' => 'piece',
                    'categorie_solution_id' => $categorie->getKey(),
                    'prix_ht' => 100000,
                    'taux_tva' => '18.00',
                ],
                [
                    'reference' => 'IMP-002',
                    'designation' => 'Article importe 2',
                    'type' => 'service',
                    'unite' => 'jour',
                    'categorie_solution_id' => $categorie->getKey(),
                    'prix_ht' => 250000,
                    'taux_tva' => '18.00',
                ],
            ],
        ]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('crees', 2);
        $reponse->assertJsonPath('mis_a_jour', 0);
        $reponse->assertJsonPath('total_soumis', 2);
        $this->assertCount(2, $reponse->json('data'));

        $this->assertDatabaseHas('suivi_article', ['reference' => 'IMP-001', 'filiale_id' => $this->filialeA->getKey()]);
        $this->assertDatabaseHas('suivi_article', ['reference' => 'IMP-002', 'filiale_id' => $this->filialeA->getKey()]);
    }

    public function test_post_import_refuse_pour_un_commercial(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');

        $reponse = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/articles/import', [
            'articles' => [$this->corpsArticleValide($this->filialeA)],
        ]);

        $reponse->assertStatus(403);
    }

    public function test_post_import_reference_en_double_dans_le_lot_rend_422_sans_code_et_naboutit_a_rien(): void
    {
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');
        $categorie = $this->categorie($this->filialeA);

        $article = [
            'reference' => 'IMP-DUP',
            'designation' => 'Article',
            'type' => 'materiel',
            'unite' => 'piece',
            'categorie_solution_id' => $categorie->getKey(),
            'prix_ht' => 10000,
            'taux_tva' => '18.00',
        ];

        $reponse = $this->requeteAvec($responsable)->postJson('/api/v1/suivi/articles/import', [
            'articles' => [$article, $article],
        ]);

        $reponse->assertStatus(422);
        $reponse->assertJsonMissingPath('code');
        $this->assertDatabaseMissing('suivi_article', ['reference' => 'IMP-DUP']);
    }

    public function test_post_import_reference_existante_en_mode_creation_seule_rend_422_atomique(): void
    {
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');
        $categorie = $this->categorie($this->filialeA);

        Article::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'reference' => 'IMP-EXIST']);

        $reponse = $this->requeteAvec($responsable)->postJson('/api/v1/suivi/articles/import', [
            'mode' => 'creation_seule',
            'articles' => [
                [
                    'reference' => 'IMP-NEUF',
                    'designation' => 'Article neuf',
                    'type' => 'materiel',
                    'unite' => 'piece',
                    'categorie_solution_id' => $categorie->getKey(),
                    'prix_ht' => 10000,
                    'taux_tva' => '18.00',
                ],
                [
                    'reference' => 'IMP-EXIST',
                    'designation' => 'Deja present',
                    'type' => 'materiel',
                    'unite' => 'piece',
                    'categorie_solution_id' => $categorie->getKey(),
                    'prix_ht' => 20000,
                    'taux_tva' => '18.00',
                ],
            ],
        ]);

        $reponse->assertStatus(422);
        $reponse->assertJsonMissingPath('code');
        // ATOMICITE : meme l'article qui precedait la ligne fautive n'a
        // pas ete cree (API-L4).
        $this->assertDatabaseMissing('suivi_article', ['reference' => 'IMP-NEUF']);
    }

    public function test_post_import_mode_creation_et_mise_a_jour_met_a_jour_sans_toucher_aux_autres_champs(): void
    {
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');
        $categorie = $this->categorie($this->filialeA);

        $article = Article::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'reference' => 'IMP-MAJ',
            'prix_ht' => 10000,
        ]);

        $reponse = $this->requeteAvec($responsable)->postJson('/api/v1/suivi/articles/import', [
            'mode' => 'creation_et_mise_a_jour',
            'articles' => [
                [
                    'reference' => 'IMP-MAJ',
                    'designation' => 'Tarif revalorise',
                    'type' => 'materiel',
                    'unite' => 'piece',
                    'categorie_solution_id' => $categorie->getKey(),
                    'prix_ht' => 99000,
                    'taux_tva' => '18.00',
                ],
            ],
        ]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('crees', 0);
        $reponse->assertJsonPath('mis_a_jour', 1);

        $this->assertDatabaseHas('suivi_article', [
            'id' => $article->getKey(),
            'prix_ht' => 99000,
        ]);
    }

    public function test_post_import_borne_de_500_articles_rend_422_sans_code(): void
    {
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');
        $categorie = $this->categorie($this->filialeA);

        $articles = [];
        for ($i = 0; $i < 501; $i++) {
            $articles[] = [
                'reference' => 'BULK-'.$i,
                'designation' => 'Article en lot',
                'type' => 'materiel',
                'unite' => 'piece',
                'categorie_solution_id' => $categorie->getKey(),
                'prix_ht' => 1000,
                'taux_tva' => '18.00',
            ];
        }

        $reponse = $this->requeteAvec($responsable)->postJson('/api/v1/suivi/articles/import', [
            'articles' => $articles,
        ]);

        $reponse->assertStatus(422);
        $reponse->assertJsonMissingPath('code');
    }

    // -----------------------------------------------------------------
    // RG-22 / RG-30 : aucune route DELETE sur le catalogue.
    // -----------------------------------------------------------------

    public function test_aucune_route_delete_sur_les_articles(): void
    {
        $article = Article::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $reponse = $this->requeteAvec($responsable)
            ->deleteJson('/api/v1/suivi/articles/'.$article->getKey());

        $this->assertContains($reponse->status(), [404, 405]);
    }

    // -----------------------------------------------------------------
    // Non-regression (mission dev-backend, ecran 91 « Code » de
    // core_fonction_decisionnelle) : categorie_solution est projetee par
    // Modules\Core\Http\Resources\ReferentielResumeResource, PARTAGEE avec
    // LigneSpectre.fonction_decisionnelle (module suivi). L'ajout d'un
    // champ 'code' pour le spectre de decision a ete fait EN LIGNE dans
    // Modules\Suivi\Http\Resources\LigneSpectreResource, PAS dans
    // ReferentielResumeResource : categorie_solution ne doit JAMAIS porter
    // un champ 'code' (categorie_solution n'a aucune colonne equivalente).
    // -----------------------------------------------------------------

    public function test_categorie_solution_d_un_article_ne_porte_pas_de_champ_code(): void
    {
        $categorie = $this->categorie($this->filialeA);
        Article::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'categorie_solution_id' => $categorie->getKey(),
        ]);

        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');

        $reponse = $this->requeteAvec($commercial)->getJson('/api/v1/suivi/articles');

        $reponse->assertOk();
        $article = collect((array) $reponse->json('data'))->first();
        $this->assertArrayHasKey('categorie_solution', $article);
        $this->assertArrayNotHasKey('code', $article['categorie_solution']);
        $this->assertSame(['id', 'libelle'], array_keys($article['categorie_solution']));
    }
}
