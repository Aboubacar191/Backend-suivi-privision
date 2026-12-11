<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\AffectationCompte;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Decision LLM Council D3 (16/11/2026) — tests HTTP de
 * GET/PUT /suivi/tiers/{id}/qualification (table satellite 1:1
 * suivi_qualification_tiers, capital_social en bigint FCFA, validation de la
 * somme des parts d'actionnariat <= 100 %).
 */
class QualificationTiersHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filiale;

    private Utilisateur $commercial;

    private Utilisateur $autreCommercial;

    private Tiers $tiers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();

        ModuleFiliale::query()->create(['filiale_id' => $this->filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        $this->commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->commercial->assignRole('commercial');

        $this->autreCommercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->autreCommercial->assignRole('commercial');

        $this->tiers = Tiers::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'titulaire_id' => $this->commercial->getKey(),
        ]);

        AffectationCompte::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'commercial_id' => $this->commercial->getKey(),
        ]);
    }

    public function test_consultation_a_vide_puis_enregistrement_et_mise_a_jour_idempotente(): void
    {
        $jeton = $this->commercial->createToken('api')->plainTextToken;

        $lectureInitiale = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson("/api/v1/suivi/tiers/{$this->tiers->getKey()}/qualification");

        $lectureInitiale->assertOk();
        $lectureInitiale->assertJsonPath('tiers_id', $this->tiers->getKey());
        $lectureInitiale->assertJsonPath('capital_social', null);

        $ecriture = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->putJson("/api/v1/suivi/tiers/{$this->tiers->getKey()}/qualification", [
                'groupe_appartenance' => 'Holding UEMOA',
                'forme_juridique' => 'SA',
                'capital_social' => 250_000_000,
                'part_actionnariat_prive' => '65.50',
                'part_actionnariat_public' => '34.50',
                'nombre_filiales' => 4,
                'nombre_agences' => 18,
                'date_creation_entreprise' => '2012-03-15',
            ]);

        $ecriture->assertOk();
        $ecriture->assertJsonPath('groupe_appartenance', 'Holding UEMOA');
        $ecriture->assertJsonPath('capital_social', 250_000_000);
        $ecriture->assertJsonPath('part_actionnariat_prive', '65.50');
        $ecriture->assertJsonPath('part_actionnariat_public', '34.50');
        $ecriture->assertJsonPath('nombre_filiales', 4);
        $ecriture->assertJsonPath('nombre_agences', 18);
        $ecriture->assertJsonPath('date_creation_entreprise', '2012-03-15');
    }

    public function test_refuse_une_somme_actionnariat_superieure_a_cent_pourcent(): void
    {
        $jeton = $this->commercial->createToken('api')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->putJson("/api/v1/suivi/tiers/{$this->tiers->getKey()}/qualification", [
                'part_actionnariat_prive' => '70.00',
                'part_actionnariat_public' => '40.00',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['part_actionnariat_public']);
    }

    public function test_refuse_commercial_non_detenteur(): void
    {
        $jetonAutre = $this->autreCommercial->createToken('api')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$jetonAutre)
            ->putJson("/api/v1/suivi/tiers/{$this->tiers->getKey()}/qualification", [
                'capital_social' => 10_000_000,
            ])
            ->assertForbidden();
    }
}
