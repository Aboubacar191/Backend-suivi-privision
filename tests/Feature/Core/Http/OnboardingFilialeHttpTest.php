<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Decision LLM Council D4 (16/11/2026) — tests HTTP de
 * POST /api/v1/filiales/onboarding (creation transactionnelle atomique
 * filiale + parametres + modules + dirigeant dg_filiale, reservee a
 * admin_groupe).
 */
class OnboardingFilialeHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Groupe $groupe;

    private Utilisateur $adminGroupe;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->creeLesRoles();

        $this->groupe = Groupe::factory()->create();
        $this->adminGroupe = Utilisateur::factory()->compteGroupe()->create();
        $this->adminGroupe->assignRole('admin_groupe');
    }

    public function test_admin_groupe_peut_onboarder_une_filiale_ses_modules_et_son_dirigeant_en_une_transaction(): void
    {
        $jeton = $this->adminGroupe->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/filiales/onboarding', [
                'filiale' => [
                    'groupe_id' => $this->groupe->getKey(),
                    'code' => 'SNDAK',
                    'raison_sociale' => 'LD Holding Senegal',
                    'pays' => 'SN',
                    'ville' => 'Dakar',
                    'devise' => 'XOF',
                ],
                'modules' => [
                    ['module' => 'suivi', 'actif' => true],
                    ['module' => 'pilotage', 'actif' => false],
                ],
                'dirigeant' => [
                    'nom' => 'Diop',
                    'prenom' => 'Moussa',
                    'email' => 'moussa.diop@ldholding.sn',
                    'telephone' => '+221770000000',
                    'fonction' => 'Directeur General Filiale',
                ],
            ]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('filiale.code', 'SNDAK');
        $reponse->assertJsonPath('filiale.ville', 'Dakar');
        $reponse->assertJsonPath('dirigeant.email', 'moussa.diop@ldholding.sn');
        $reponse->assertJsonPath('dirigeant.roles', ['dg_filiale']);

        $filialeId = (int) $reponse->json('filiale.id');
        $this->assertTrue(ModuleFiliale::query()->where('filiale_id', $filialeId)->where('module', 'suivi')->where('actif', true)->exists());
        $this->assertTrue(ModuleFiliale::query()->where('filiale_id', $filialeId)->where('module', 'pilotage')->where('actif', false)->exists());
    }

    public function test_un_role_non_admin_groupe_ne_peut_pas_appeler_onboarding(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        $dg = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $dg->assignRole('dg_filiale');

        $jeton = $dg->createToken('api')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/filiales/onboarding', [
                'filiale' => [
                    'groupe_id' => $this->groupe->getKey(),
                    'code' => 'MLBAM',
                    'raison_sociale' => 'LD Holding Mali',
                    'pays' => 'ML',
                ],
                'modules' => [
                    ['module' => 'suivi', 'actif' => true],
                ],
                'dirigeant' => [
                    'nom' => 'Traore',
                    'prenom' => 'Amadou',
                    'email' => 'amadou.traore@ldholding.ml',
                ],
            ])
            ->assertForbidden();
    }
}
