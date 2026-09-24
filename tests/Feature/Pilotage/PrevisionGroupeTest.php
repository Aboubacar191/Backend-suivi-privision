<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\JeuHypotheses;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L7 operationId=consulterPrevisionsGroupe — GET /pilotage/previsions/
 * groupe (EF-P8.4, ARCHI-L7-ADDENDUM, ADR-L7-11).
 *
 * T2 de preuve_par_inversion, COTE PILOTAGE — meme mise en place que
 * tests/Feature/Suivi/TableauDeBordGroupeTest.php : dirigeant_groupe PUR
 * (piege nomme, pas le bon temoin du whereIn explicite), perimetre = [A]
 * SEULE, trois filiales avec des donnees DIFFERENTES et connues.
 */
class PrevisionGroupeTest extends TestCase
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
            ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'pilotage', 'actif' => true]);
        }

        JeuHypotheses::factory()->actif()->for($filialeA, 'filiale')->create(['objectif_ca' => 100_000_000]);
        $pisteA = Piste::factory()->for($filialeA, 'filiale')->create();
        Devis::factory()->for($filialeA, 'filiale')->for($pisteA, 'piste')->create([
            'statut' => 'accepte',
            'date_acceptation' => now()->toDateString(),
            'total_ht' => 5_000_000,
        ]);

        // B : jeu et CA DIFFERENTS — DOIT ETRE ABSENT.
        JeuHypotheses::factory()->actif()->for($filialeB, 'filiale')->create(['objectif_ca' => 999_999_999]);
        $pisteB = Piste::factory()->for($filialeB, 'filiale')->create();
        Devis::factory()->for($filialeB, 'filiale')->for($pisteB, 'piste')->create([
            'statut' => 'accepte',
            'date_acceptation' => now()->toDateString(),
            'total_ht' => 7_000_000,
        ]);

        // C : aucun jeu, un CA — DOIT ETRE ABSENT.
        $pisteC = Piste::factory()->for($filialeC, 'filiale')->create();
        Devis::factory()->for($filialeC, 'filiale')->for($pisteC, 'piste')->create([
            'statut' => 'accepte',
            'date_acceptation' => now()->toDateString(),
            'total_ht' => 1_000_000,
        ]);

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
            ->getJson('/api/v1/pilotage/previsions/groupe');

        $reponse->assertOk();
        $reponse->assertJsonCount(1, 'par_filiale');
        $reponse->assertJsonPath('filiales_retenues', 1);
        $reponse->assertJsonPath('par_filiale.0.filiale.id', $filialeA->getKey());
        $reponse->assertJsonPath('par_filiale.0.objectif_ca', 100_000_000);
        $reponse->assertJsonPath('par_filiale.0.ca_signe', 5_000_000);
        $reponse->assertJsonPath('totaux.objectif_ca', 100_000_000);
        $reponse->assertJsonPath('totaux.ca_signe', 5_000_000);
        $reponse->assertJsonPath('totaux.filiales_sans_jeu', 0);

        $corps = $reponse->json();
        $idsRendus = array_column(array_column($corps['par_filiale'], 'filiale'), 'id');
        $this->assertNotContains($filialeB->getKey(), $idsRendus);
        $this->assertNotContains($filialeC->getKey(), $idsRendus);
    }

    public function test_perimetre_vide_rend_404(): void
    {
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/pilotage/previsions/groupe');

        $reponse->assertStatus(404);
    }

    public function test_role_non_dirigeant_groupe_rend_404(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'pilotage', 'actif' => true]);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/pilotage/previsions/groupe');

        $reponse->assertStatus(404);
    }

    public function test_x_filiale_id_hors_perimetre_rend_403(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeHorsPerimetre = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filialeA->getKey(), 'module' => 'pilotage', 'actif' => true]);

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
            ->getJson('/api/v1/pilotage/previsions/groupe');

        $reponse->assertStatus(403);
    }

    public function test_filtre_filiale_id_hors_perimetre_rend_200_vide(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeHorsPerimetre = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filialeA->getKey(), 'module' => 'pilotage', 'actif' => true]);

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
            ->getJson('/api/v1/pilotage/previsions/groupe?filiale_id[]='.$filialeHorsPerimetre->getKey());

        $reponse->assertOk();
        $reponse->assertJsonPath('filiales_retenues', 0);
        $reponse->assertJsonCount(0, 'par_filiale');
    }
}
