<?php

namespace Tests\Feature\Core\Http;

use Database\Factories\Core\UtilisateurFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L1 tag Utilisateurs — GET/POST /utilisateurs, PATCH /{id},
 * POST /{id}/desactiver — CA-19, CA-20, pagination, N+1.
 */
class UtilisateursHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    // CA-19, volet structure : admin_groupe gere bien la structure et les
    // acces (creation d'un utilisateur).
    public function test_ca19_admin_groupe_cree_un_utilisateur_sans_mot_de_passe_transmis(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/utilisateurs', [
            'nom' => 'Diallo',
            'prenom' => 'Fatou',
            'email' => 'fatou.diallo@pilocom.test',
            'filiale_id' => $filiale->getKey(),
            'roles' => ['commercial'],
        ]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('email', 'fatou.diallo@pilocom.test');
        $reponse->assertJsonPath('roles', ['commercial']);
        // BUG-L1-03 (QA-L1) : sans refresh() dans ServiceUtilisateur::creer(),
        // actif (DEFAULT PostgreSQL) sortait a null dans le 201.
        $reponse->assertJsonPath('actif', true);
        $this->assertStringNotContainsString('password', $reponse->getContent());

        $cree = Utilisateur::query()->where('email', 'fatou.diallo@pilocom.test')->firstOrFail();
        $this->assertTrue($cree->hasRole('commercial'));
        // EF-1.5 : le mot de passe genere est ALEATOIRE et INUTILISABLE tel
        // quel — jamais le mot de passe par defaut des fabriques de test.
        $this->assertNotSame(UtilisateurFactory::motDePasseClair(), $cree->password);
    }

    // CA-19, volet structure : commercial (role commercial, pas admin) ne
    // peut pas creer d'utilisateur -> 403.
    public function test_commercial_ne_peut_pas_creer_un_utilisateur(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $commercial = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $commercial->assignRole('commercial');
        $jeton = $commercial->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/utilisateurs', [
            'nom' => 'X', 'prenom' => 'Y', 'email' => 'x@y.test', 'roles' => ['commercial'],
        ]);

        $reponse->assertStatus(403);
        $reponse->assertJsonPath('code', 'RG-06'); // BUG-L1-02 (QA-L1)
    }

    // Email deja utilise -> 409 code EF-1.3 (pas 422).
    public function test_email_deja_pris_renvoie_409(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        Utilisateur::factory()->for($filiale, 'filiale')->create(['email' => 'existe@pilocom.test']);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/utilisateurs', [
            'nom' => 'A', 'prenom' => 'B', 'email' => 'existe@pilocom.test', 'roles' => ['commercial'],
        ]);

        $reponse->assertStatus(409);
        $reponse->assertJson(['code' => 'EF-1.3']);
    }

    // actif transmis sur PATCH /utilisateurs/{id} -> 422 (seule voie :
    // POST /utilisateurs/{id}/desactiver).
    public function test_actif_transmis_sur_patch_renvoie_422(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $cible = Utilisateur::factory()->for($filiale, 'filiale')->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/utilisateurs/'.$cible->getKey(), ['actif' => false]);

        $reponse->assertStatus(422);
    }

    // CA-20 : la desactivation appelle le contrat RG-23. En L1, aucun
    // fournisseur reel n'est branche -> etat 'indetermine', 200 avec
    // avertissements explicites (ADR-L1-07).
    public function test_ca20_desactivation_aboutit_avec_avertissements_en_l1(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $cible = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $cible->assignRole('commercial');

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/utilisateurs/'.$cible->getKey().'/desactiver');

        $reponse->assertOk();
        $reponse->assertJsonPath('etat_verification', 'indetermine');
        $reponse->assertJsonPath('utilisateur.actif', false);
        $this->assertNotEmpty($reponse->json('avertissements'));

        $this->assertDatabaseHas('core.journal_audit', [
            'utilisateur_id' => $admin->getKey(),
            'action' => 'desactivation_utilisateur',
        ]);

        // Le jeton du compte desactive cesse de fonctionner immediatement
        // (ADR-L1-08, cas limite SPEC-L1).
        $this->assertSame(0, $cible->fresh()->tokens()->count());
    }

    // Un utilisateur desactive dont le jeton Sanctum est encore valide ne
    // peut plus rien faire : le garde verifie utilisateur.actif a chaque
    // requete (ADR-L1-08, couche 2).
    public function test_jeton_dun_compte_desactive_cesse_de_fonctionner(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $cible = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $cible->assignRole('commercial');
        $jetonCible = $cible->createToken('api')->plainTextToken;

        // Desactivation par UPDATE direct (pas par le service), pour
        // prouver la couche 2 (garde) independamment de la couche 1
        // (purge par le service).
        $cible->forceFill(['actif' => false])->save();

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jetonCible)->getJson('/api/v1/moi');

        $reponse->assertStatus(401);
    }

    // Pagination : defaut 25, un par_page=1000 est RAMENE a 100, jamais
    // honore, jamais rejete.
    public function test_pagination_par_page_est_plafonnee_a_cent(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        Utilisateur::factory()->for($filiale, 'filiale')->count(120)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $defaut = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/utilisateurs');
        $defaut->assertOk();
        $defaut->assertJsonPath('meta.par_page', 25);
        $this->assertCount(25, $defaut->json('data'));

        $trop = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/utilisateurs?par_page=1000');
        $trop->assertOk();
        $trop->assertJsonPath('meta.par_page', 100);
        $this->assertCount(100, $trop->json('data'));
        $this->assertLessThanOrEqual(100, count($trop->json('data')));
    }

    // equipe_id hors perimetre : JAMAIS elargissant, liste vide plutot
    // qu'une erreur (API-L1 § listerUtilisateurs).
    public function test_filtre_equipe_id_hors_perimetre_rend_une_liste_vide(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        $equipeA = Equipe::factory()->for($filialeA, 'filiale')->create();
        $equipeB = Equipe::factory()->for($filialeB, 'filiale')->create();

        $dgA = Utilisateur::factory()->for($filialeA, 'filiale')->create();
        $dgA->assignRole('dg_filiale');
        $jeton = $dgA->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/utilisateurs?equipe_id='.$equipeB->getKey());

        $reponse->assertOk();
        $this->assertSame([], $reponse->json('data'));
    }

    // Aucune requete N+1 sur GET /utilisateurs (docs/tests.md §5).
    public function test_aucune_requete_n_plus_un_sur_la_liste_des_utilisateurs(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $equipe = Equipe::factory()->for($filiale, 'filiale')->create();
        Utilisateur::factory()->for($filiale, 'filiale')->count(30)->create(['equipe_id' => $equipe->getKey()]);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        DB::enableQueryLog();
        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/utilisateurs?par_page=30');
        $nombreRequetes = count(DB::getQueryLog());
        DB::disableQueryLog();

        $reponse->assertOk();
        $this->assertLessThan(15, $nombreRequetes, 'La liste des utilisateurs ne doit pas generer de N+1 (docs/tests.md §5).');
    }
}
