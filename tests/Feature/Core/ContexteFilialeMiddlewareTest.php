<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L1 § filtres_cumules.filtre_2_perimetre.resolution_de_X_Filiale_Id
 * — CA-16, CA-17, RGL1-03.
 */
class ContexteFilialeMiddlewareTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        Route::middleware(['auth:sanctum', 'contexte.filiale'])->get(
            '/test-contexte/filiales-visibles',
            fn () => response()->json(['filiales' => request()->user()->filialesAutorisees()])
        );
    }

    // CA-16 : un utilisateur mono-filiale envoie X-Filiale-Id designant une
    // autre filiale -> IGNORE, la reponse reste limitee a SA propre filiale.
    public function test_en_tete_ignore_pour_un_role_mono_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $commercial = Utilisateur::factory()->for($filialeA, 'filiale')->create();
        $commercial->assignRole('commercial');
        $jeton = $commercial->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->withHeader('X-Filiale-Id', (string) $filialeB->getKey())
            ->getJson('/test-contexte/filiales-visibles');

        $reponse->assertOk();
        $reponse->assertJson(['filiales' => [$filialeA->getKey()]]);
    }

    // CA-17 : un dirigeant groupe envoie X-Filiale-Id hors de son perimetre
    // -> 403, journalise.
    public function test_en_tete_hors_perimetre_pour_role_multi_filiale_renvoie_403_et_journalise(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        $admin = Utilisateur::factory()->compteGroupe()->create();

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->withHeader('X-Filiale-Id', (string) $filialeB->getKey())
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->getJson('/test-contexte/filiales-visibles');

        $reponse->assertStatus(403);
        $reponse->assertJson(['code' => 'RG-06']);

        $this->assertDatabaseHas('core_journal_audit', [
            'utilisateur_id' => $dirigeant->getKey(),
            'action' => 'refus_perimetre',
            'ip' => '198.51.100.7',
        ]);
    }

    // Regle 5 : X-Filiale-Id DANS le perimetre => le contexte se REDUIT a
    // cette seule filiale (jamais un elargissement).
    public function test_en_tete_dans_le_perimetre_restreint_le_contexte_a_cette_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        $admin = Utilisateur::factory()->compteGroupe()->create();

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
            ->getJson('/test-contexte/filiales-visibles');

        $reponse->assertOk();
        $reponse->assertJson(['filiales' => [$filialeA->getKey()]]);
    }

    // Regle 2 : role multi-filiale, en-tete ABSENT -> tout le perimetre.
    public function test_absence_den_tete_rend_tout_le_perimetre(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        $admin = Utilisateur::factory()->compteGroupe()->create();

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
            ->getJson('/test-contexte/filiales-visibles');

        $reponse->assertOk();
        $corps = $reponse->json('filiales');
        sort($corps);
        $attendu = [$filialeA->getKey(), $filialeB->getKey()];
        sort($attendu);
        $this->assertSame($attendu, $corps);
    }

    // Regle 3 : role multi-filiale, en-tete NON ENTIER -> 422.
    public function test_en_tete_non_entier_renvoie_422(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->withHeader('X-Filiale-Id', 'pas-un-entier')
            ->getJson('/test-contexte/filiales-visibles');

        $reponse->assertStatus(422);
        $reponse->assertJsonStructure(['message', 'errors' => ['X-Filiale-Id']]);
    }

    // Une filiale INEXISTANTE recoit le MEME 403 qu'une filiale hors
    // perimetre (indiscernable, contre l'enumeration).
    public function test_filiale_inexistante_recoit_le_meme_403(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->withHeader('X-Filiale-Id', '999999')
            ->getJson('/test-contexte/filiales-visibles');

        $reponse->assertStatus(403);
    }
}
