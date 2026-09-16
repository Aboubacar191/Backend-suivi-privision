<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L1 tag Organisation (filiales, equipes) et tag Modules — bout en
 * bout, base PostgreSQL reelle.
 */
class OrganisationHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    // EF-1.1 : admin_groupe cree une filiale ; dg_filiale (lecture seule)
    // ne peut pas.
    public function test_seul_admin_groupe_cree_une_filiale(): void
    {
        $groupe = Groupe::factory()->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/filiales', [
            'groupe_id' => $groupe->getKey(),
            'code' => 'ABJ01',
            'raison_sociale' => 'Filiale Abidjan',
            'pays' => 'CI',
        ]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('code', 'ABJ01');
        $reponse->assertJsonPath('devise', 'XOF');
        // BUG-L1-03 (QA-L1) : sans refresh() dans ServiceFiliale::creer(),
        // actif (DEFAULT PostgreSQL) sortait a null dans le 201.
        $reponse->assertJsonPath('actif', true);

        $filiale = Filiale::query()->where('code', 'ABJ01')->firstOrFail();

        $dg = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dg->assignRole('dg_filiale');
        $jetonDg = $dg->createToken('api')->plainTextToken;

        // Le garde 'sanctum' (Illuminate\Auth\RequestGuard) memoise
        // l'utilisateur resolu par INSTANCE de garde, laquelle persiste
        // entre deux appels HTTP dans le MEME test (aucun redemarrage
        // d'application entre deux postJson()). Sans ce forgetGuards(), la
        // seconde requete reutiliserait le $admin resolu par la premiere,
        // meme jeton different envoye (meme mecanisme que CA-15).
        Auth::forgetGuards();

        $refuse = $this->withHeader('Authorization', 'Bearer '.$jetonDg)->postJson('/api/v1/filiales', [
            'groupe_id' => $groupe->getKey(), 'code' => 'ABJ02', 'raison_sociale' => 'Autre', 'pays' => 'CI',
        ]);
        $refuse->assertStatus(403);
        // BUG-L1-02 (QA-L1) : le renderer etait enregistre sur
        // AuthorizationException, jamais atteint (convertie en
        // AccessDeniedHttpException avant tout renderer) — le 403 sortait
        // sans code, en anglais. Enregistre desormais sur
        // AccessDeniedHttpException.
        $refuse->assertJsonPath('code', 'RG-06');
        $this->assertSame('Cette action n\'est pas autorisee.', $refuse->json('message'));
    }

    // EF-1.1 : 409 si la filiale porte encore des utilisateurs actifs.
    public function test_desactiver_une_filiale_qui_porte_des_utilisateurs_actifs_renvoie_409(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        Utilisateur::factory()->for($filiale, 'filiale')->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/filiales/'.$filiale->getKey(), ['actif' => false]);

        $reponse->assertStatus(409);
        $reponse->assertJson(['code' => 'EF-1.1']);
    }

    // EF-1.2 : dg_filiale lit les equipes mais ne cree rien (matrice CDC § 6).
    public function test_dg_filiale_ne_peut_pas_creer_une_equipe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $dg = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dg->assignRole('dg_filiale');
        $jeton = $dg->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/equipes', [
            'filiale_id' => $filiale->getKey(),
            'libelle' => 'Equipe commerciale',
        ]);

        $reponse->assertStatus(403);
        $reponse->assertJsonPath('code', 'RG-06'); // BUG-L1-02 (QA-L1)
    }

    // BUG-L1-03 (QA-L1) : sans refresh() dans ServiceEquipe::creer(), actif
    // (DEFAULT PostgreSQL) sortait a null dans le 201.
    public function test_creation_equipe_rend_actif_non_nul(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/equipes', [
            'filiale_id' => $filiale->getKey(),
            'libelle' => 'Equipe commerciale',
        ]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('actif', true);
    }

    // responsable_id doit appartenir a la MEME filiale que l'equipe -> 422.
    public function test_responsable_hors_filiale_renvoie_422(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        $responsableAutreFiliale = Utilisateur::factory()->for($filialeB, 'filiale')->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/equipes', [
            'filiale_id' => $filialeA->getKey(),
            'libelle' => 'Equipe test',
            'responsable_id' => $responsableAutreFiliale->getKey(),
        ]);

        $reponse->assertStatus(422);
    }

    // US-14, CA-18 : activation/desactivation des modules par filiale,
    // reflétée immediatement sur GET /filiales/{id}/modules (invalidation
    // du cache d'activation).
    public function test_admin_active_le_module_suivi_et_le_voit_immediatement(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $avant = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/filiales/'.$filiale->getKey().'/modules');
        $avant->assertOk();
        $avant->assertJsonCount(2, 'data');
        foreach ($avant->json('data') as $ligne) {
            $this->assertFalse($ligne['actif']);
        }

        $activation = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->putJson('/api/v1/filiales/'.$filiale->getKey().'/modules', [
                'modules' => [
                    ['module' => 'suivi', 'actif' => true],
                    ['module' => 'pilotage', 'actif' => false],
                ],
            ]);
        $activation->assertOk();

        $apres = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/filiales/'.$filiale->getKey().'/modules');
        $apres->assertOk();
        $modulesActifs = collect((array) $apres->json('data'))->where('actif', true)->pluck('module')->values()->all();
        $this->assertSame(['suivi'], $modulesActifs);

        $this->assertDatabaseHas('core.journal_audit', [
            'utilisateur_id' => $admin->getKey(),
            'action' => 'activation_module',
        ]);
    }

    // Seul admin_groupe gere les modules.
    public function test_commercial_ne_peut_pas_activer_un_module(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => false]);

        $commercial = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $commercial->assignRole('commercial');
        $jeton = $commercial->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->putJson('/api/v1/filiales/'.$filiale->getKey().'/modules', [
                'modules' => [['module' => 'suivi', 'actif' => true]],
            ]);

        $reponse->assertStatus(403);
    }
}
