<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L1 § filtres_cumules.filtre_1_module_actif — RGL1-02, CA-18, EC-04.
 *
 * « En L1 aucune route /pilotage n'existe : le test s'ecrit sur une route de
 * test enregistree dans le groupe protege, et il sera rejoue tel quel sur
 * les vraies routes en L5. »
 */
class ModuleActifMiddlewareTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        Route::middleware(['auth:sanctum', 'module:pilotage'])->get(
            '/test-module/pilotage/ping',
            fn () => response()->noContent()
        );
    }

    // CA-18 : module inactif -> 404, JAMAIS 403.
    public function test_module_inactif_renvoie_404_jamais_403(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'pilotage', 'actif' => false]);

        $utilisateur = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $utilisateur->assignRole('commercial');
        $jeton = $utilisateur->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/test-module/pilotage/ping');

        $reponse->assertStatus(404);
    }

    // Ligne ABSENTE de core.module_filiale : vaut inactive, meme 404.
    public function test_ligne_absente_vaut_inactive(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        // Aucune ligne core.module_filiale creee pour cette filiale.

        $utilisateur = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $utilisateur->assignRole('commercial');
        $jeton = $utilisateur->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/test-module/pilotage/ping');

        $reponse->assertStatus(404);
    }

    public function test_module_actif_laisse_passer(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'pilotage', 'actif' => true]);

        $utilisateur = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $utilisateur->assignRole('commercial');
        $jeton = $utilisateur->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/test-module/pilotage/ping');

        $reponse->assertNoContent();
    }

    // Role multi-filiale : le module s'evalue sur la filiale designee par
    // X-Filiale-Id (aucun perimetre a verifier a ce niveau, filtre 1 avant
    // filtre 2).
    public function test_role_multi_filiale_utilise_len_tete_x_filiale_id(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeActive = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filialeActive->getKey(), 'module' => 'pilotage', 'actif' => true]);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->withHeader('X-Filiale-Id', (string) $filialeActive->getKey())
            ->getJson('/test-module/pilotage/ping');

        $reponse->assertNoContent();
    }
}
