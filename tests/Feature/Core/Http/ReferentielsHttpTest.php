<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\OrigineContact;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L1 tag Referentiels (les cinq referentiels de filiale, ADR-L1-06) —
 * CA-22, CA-23, CA-24, pagination, N+1. Un seul referentiel (origines de
 * contact) est teste en profondeur : les quatre autres partagent le MEME
 * controleur abstrait et la MEME Resource (ADR-L1-06), un doublon complet
 * n'apporterait rien de plus que la preuve deja faite.
 */
class ReferentielsHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    // CA-23 : responsable_commercial cree, modifie et reordonne un element
    // de referentiel de SA filiale.
    public function test_ca23_responsable_commercial_gere_le_referentiel_de_sa_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $creation = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/referentiels/origines-contact', ['libelle' => 'Salon professionnel']);
        $creation->assertStatus(201);
        $creation->assertJsonPath('filiale_id', $filiale->getKey());
        // BUG-L1-03 (QA-L1) : create() ne relit pas les DEFAULT PostgreSQL —
        // sans refresh() dans ServiceReferentiel::creer(), ces deux champs
        // requis par API-L1 sortaient a null dans le 201.
        $creation->assertJsonPath('actif', true);
        $creation->assertJsonPath('ordre', 0);
        $id = $creation->json('id');

        $modification = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/referentiels/origines-contact/'.$id, ['libelle' => 'Salon professionnel 2026']);
        $modification->assertOk();
        $modification->assertJsonPath('libelle', 'Salon professionnel 2026');

        $reordonnancement = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->putJson('/api/v1/referentiels/origines-contact/ordre', [
                'elements' => [['id' => $id, 'ordre' => 5]],
            ]);
        $reordonnancement->assertNoContent();
        $this->assertSame(5, OrigineContact::query()->findOrFail($id)->ordre);

        // RG-18, CA-24 : desactivation, jamais suppression.
        $desactivation = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/referentiels/origines-contact/'.$id, ['actif' => false]);
        $desactivation->assertOk();
        $desactivation->assertJsonPath('actif', false);
        $this->assertDatabaseHas('core.origine_contact', ['id' => $id, 'actif' => false]);
    }

    // CA-22, CA-23 : les referentiels d'une filiale B restent invisibles et
    // intouchables pour un utilisateur de la filiale A.
    public function test_ca22_une_filiale_ne_voit_ni_ne_modifie_le_referentiel_dune_autre(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        OrigineContact::factory()->for($filialeA, 'filiale')->create(['libelle' => 'Origine A']);
        $origineB = OrigineContact::factory()->for($filialeB, 'filiale')->create(['libelle' => 'Origine B']);

        $responsableA = Utilisateur::factory()->for($filialeA, 'filiale')->create();
        $responsableA->assignRole('responsable_commercial');
        $jeton = $responsableA->createToken('api')->plainTextToken;

        // Invisible en liste.
        $liste = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/referentiels/origines-contact');
        $liste->assertOk();
        $libelles = collect((array) $liste->json('data'))->pluck('libelle')->all();
        $this->assertContains('Origine A', $libelles);
        $this->assertNotContains('Origine B', $libelles);

        // Intouchable en modification : 404 (cloisonnee par le Global Scope,
        // API-L1 § Err404 « inexistante OU hors perimetre »).
        $modification = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/referentiels/origines-contact/'.$origineB->getKey(), ['libelle' => 'Piratee']);
        $modification->assertStatus(404);

        $this->assertDatabaseHas('core.origine_contact', ['id' => $origineB->getKey(), 'libelle' => 'Origine B']);
    }

    // Commercial (role commercial) lit mais ne peut rien creer.
    public function test_commercial_lit_mais_ne_cree_pas_de_referentiel(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        OrigineContact::factory()->for($filiale, 'filiale')->create();

        $commercial = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $commercial->assignRole('commercial');
        $jeton = $commercial->createToken('api')->plainTextToken;

        $liste = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/referentiels/origines-contact');
        $liste->assertOk();

        $creation = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/referentiels/origines-contact', ['libelle' => 'Interdit']);
        $creation->assertStatus(403);
    }

    // Libelle deja utilise dans la filiale -> 409 (pas 422), code EF-2.3.
    public function test_libelle_deja_utilise_dans_la_filiale_renvoie_409(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        OrigineContact::factory()->for($filiale, 'filiale')->create(['libelle' => 'Salon']);

        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/referentiels/origines-contact', ['libelle' => 'Salon']);

        $reponse->assertStatus(409);
        $reponse->assertJson(['code' => 'EF-2.3']);
    }

    // CA-24 : aucune route DELETE n'est exposee sur les referentiels.
    public function test_ca24_aucune_route_delete_nest_exposee(): void
    {
        $routesDelete = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (in_array('DELETE', $route->methods(), true) && str_contains($route->uri(), 'referentiels')) {
                $routesDelete[] = $route->uri();
            }
        }

        $this->assertCount(0, $routesDelete, 'RG-18, CA-24 : aucune route DELETE ne doit exister sur les referentiels.');

        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $origine = OrigineContact::factory()->for($filiale, 'filiale')->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $suppression = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->deleteJson('/api/v1/referentiels/origines-contact/'.$origine->getKey());

        $this->assertContains($suppression->status(), [404, 405]);
        $this->assertDatabaseHas('core.origine_contact', ['id' => $origine->getKey()]);
    }

    // Pagination : defaut 25, un par_page=1000 est plafonne a 100.
    public function test_pagination_est_plafonnee_a_cent_sur_les_referentiels(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        OrigineContact::factory()->for($filiale, 'filiale')->count(150)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/origines-contact?par_page=1000');

        $reponse->assertOk();
        $reponse->assertJsonPath('meta.par_page', 100);
        $this->assertCount(100, $reponse->json('data'));
        $this->assertSame(150, $reponse->json('meta.total'));
    }

    // Aucune requete N+1 sur la liste des referentiels (docs/tests.md §5).
    public function test_aucune_requete_n_plus_un_sur_la_liste_des_referentiels(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        OrigineContact::factory()->for($filiale, 'filiale')->count(40)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        DB::enableQueryLog();
        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/origines-contact?par_page=40');
        $nombreRequetes = count(DB::getQueryLog());
        DB::disableQueryLog();

        $reponse->assertOk();
        $this->assertLessThan(10, $nombreRequetes, 'La liste des referentiels ne doit pas generer de N+1.');
    }

    // type_activite : seul referentiel a porter compte_rdv (RG-P12), et son
    // propre controleur/FormRequest (EcritureTypeActiviteRequest), preuve
    // que la factorisation ADR-L1-06 n'ecrase pas l'exception.
    public function test_type_activite_porte_compte_rdv(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/referentiels/types-activite', ['libelle' => 'Rendez-vous', 'compte_rdv' => true]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('compte_rdv', true);

        $filtre = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/types-activite?compte_rdv=true');
        $filtre->assertOk();
        $this->assertCount(1, $filtre->json('data'));
    }

    // BUG-L1-03 (QA-L1) : compte_rdv absent du corps -> DEFAULT PostgreSQL
    // (false) doit etre relu et rendu, pas null.
    public function test_creation_type_activite_sans_compte_rdv_rend_le_defaut_false(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/referentiels/types-activite', ['libelle' => 'Appel de qualification']);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('compte_rdv', false);
        $reponse->assertJsonPath('actif', true);
        $reponse->assertJsonPath('ordre', 0);
    }
}
