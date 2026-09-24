<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L7 operationId=tableauDeBordGroupeSuivi — GET /suivi/tableaux-de-bord/
 * groupe (EF-12.3, ARCHI-L7-ADDENDUM, ADR-L7-11).
 *
 * T2 de preuve_par_inversion, COTE SUIVI — mise en place EXACTE de
 * l'addendum : trois filiales A, B, C, module actif sur les trois, un
 * dirigeant_groupe PUR (pas de cumul, PIEGE NOMME : ce compte n'est PAS le
 * bon temoin du whereIn explicite, voir tests/Feature/Core/
 * PerimetreDeConsolidationTest.php pour T3, le vrai temoin), perimetre =
 * [A] SEULE. Donnees dans les trois filiales, en nombres DIFFERENTS et
 * connus.
 */
class TableauDeBordGroupeTest extends TestCase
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
            ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);
        }

        // A : 2 pistes (1 gagnee), 3 activites, 2 devis emis (1 accepte).
        Piste::factory()->for($filialeA, 'filiale')->count(2)->sequence(['statut' => 'gagnee'], ['statut' => 'en_cours'])->create();
        Activite::factory()->for($filialeA, 'filiale')->count(3)->create();
        Devis::factory()->for($filialeA, 'filiale')->emis()->create(['statut' => 'accepte', 'date_acceptation' => now()->toDateString()]);
        Devis::factory()->for($filialeA, 'filiale')->emis()->create();

        // B : 5 pistes, 1 activite, 1 devis emis — DOIT ETRE ABSENT.
        Piste::factory()->for($filialeB, 'filiale')->count(5)->create();
        Activite::factory()->for($filialeB, 'filiale')->count(1)->create();
        Devis::factory()->for($filialeB, 'filiale')->emis()->create();

        // C : 9 pistes — DOIT ETRE ABSENT.
        Piste::factory()->for($filialeC, 'filiale')->count(9)->create();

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
            ->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertOk();
        $reponse->assertJsonCount(1, 'par_filiale');
        $reponse->assertJsonPath('filiales_retenues', 1);
        $reponse->assertJsonPath('par_filiale.0.filiale.id', $filialeA->getKey());
        $reponse->assertJsonPath('par_filiale.0.pistes', 2);
        $reponse->assertJsonPath('par_filiale.0.pistes_gagnees', 1);
        $reponse->assertJsonPath('par_filiale.0.activites', 3);
        $reponse->assertJsonPath('par_filiale.0.devis_emis', 2);
        $reponse->assertJsonPath('par_filiale.0.montant_devis_acceptes', 1000000);
        $reponse->assertJsonPath('totaux.pistes', 2);
        $reponse->assertJsonPath('totaux.activites', 3);
        $reponse->assertJsonPath('totaux.devis_emis', 2);

        // AUCUN IDENTIFIANT DE B NI DE C n'apparait nulle part.
        $corps = $reponse->json();
        $filialesRendues = array_column($corps['par_filiale'], 'filiale');
        $idsRendus = array_column($filialesRendues, 'id');
        $this->assertNotContains($filialeB->getKey(), $idsRendus);
        $this->assertNotContains($filialeC->getKey(), $idsRendus);
    }

    public function test_perimetre_vide_rend_404(): void
    {
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertStatus(404);
    }

    public function test_role_non_dirigeant_groupe_rend_404(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertStatus(404);
    }

    // X-Filiale-Id RETRECIT (ADR-L7-11) : dans le perimetre -> consolidation
    // sur cette seule filiale, JAMAIS 403.
    public function test_x_filiale_id_dans_le_perimetre_retrecit(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        foreach ([$filialeA, $filialeB] as $filiale) {
            ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);
        }

        Piste::factory()->for($filialeA, 'filiale')->count(1)->create();
        Piste::factory()->for($filialeB, 'filiale')->count(4)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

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
            ->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertOk();
        $reponse->assertJsonCount(1, 'par_filiale');
        $reponse->assertJsonPath('par_filiale.0.filiale.id', $filialeA->getKey());
        $reponse->assertJsonPath('par_filiale.0.pistes', 1);
    }

    // X-Filiale-Id HORS perimetre -> 403 ET journalise (ContexteFiliale,
    // INCHANGE — la cause (2) survit sur cette route de consolidation).
    public function test_x_filiale_id_hors_perimetre_rend_403(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeHorsPerimetre = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filialeA->getKey(), 'module' => 'suivi', 'actif' => true]);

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
            ->getJson('/api/v1/suivi/tableaux-de-bord/groupe');

        $reponse->assertStatus(403);
    }

    // ?filiale_id EST INTERSECTE et ne rend JAMAIS 403.
    public function test_filtre_filiale_id_hors_perimetre_rend_200_vide(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeHorsPerimetre = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filialeA->getKey(), 'module' => 'suivi', 'actif' => true]);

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
            ->getJson('/api/v1/suivi/tableaux-de-bord/groupe?filiale_id[]='.$filialeHorsPerimetre->getKey());

        $reponse->assertOk();
        $reponse->assertJsonPath('filiales_retenues', 0);
        $reponse->assertJsonCount(0, 'par_filiale');
    }
}
