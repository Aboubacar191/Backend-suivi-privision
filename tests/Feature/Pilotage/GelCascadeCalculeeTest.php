<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\CascadeCalculee;
use Modules\Pilotage\Models\JeuHypotheses;
use Tests\TestCase;

/**
 * ADR-L6-05 (FAMILLE 3), ET-P04 — preuve, contre PostgreSQL reel, que
 * trg_cascade_calculee_gel refuse TOUTE operation (INSERT/UPDATE/DELETE) sur
 * pilotage.cascade_calculee des que le jeu parent est 'actif' ou 'archive' :
 * la cascade d'un jeu active est FIGEE AVEC LUI. Elle reste ecrivable tant
 * que le jeu est en 'brouillon' ou 'en_validation'
 * (Pilotage\Services\EnregistrementCascade, mission separee).
 */
class GelCascadeCalculeeTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
    }

    public function test_le_trigger_refuse_linsert_sur_un_jeu_actif(): void
    {
        $jeu = JeuHypotheses::factory()->actif()->create(['filiale_id' => $this->filiale->getKey()]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_cascade_figee');

        CascadeCalculee::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);
    }

    public function test_le_trigger_refuse_lupdate_sur_un_jeu_actif(): void
    {
        $jeu = JeuHypotheses::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $ligne = CascadeCalculee::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);
        $this->activer($jeu);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_cascade_figee');

        DB::statement('UPDATE pilotage.cascade_calculee SET affaires = ? WHERE id = ?', [99, $ligne->id]);
    }

    public function test_le_trigger_refuse_le_delete_sur_un_jeu_actif(): void
    {
        $jeu = JeuHypotheses::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $ligne = CascadeCalculee::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);
        $this->activer($jeu);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_cascade_figee');

        DB::statement('DELETE FROM pilotage.cascade_calculee WHERE id = ?', [$ligne->id]);
    }

    public function test_le_trigger_refuse_lupdate_sur_un_jeu_archive(): void
    {
        $jeu = JeuHypotheses::factory()->archive()->create(['filiale_id' => $this->filiale->getKey()]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_cascade_figee');

        CascadeCalculee::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);
    }

    public function test_le_trigger_accepte_lecriture_sur_un_jeu_brouillon(): void
    {
        $jeu = JeuHypotheses::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $ligne = CascadeCalculee::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);

        $this->assertNotNull($ligne->getKey());
    }

    public function test_le_trigger_accepte_lecriture_sur_un_jeu_en_validation(): void
    {
        $jeu = JeuHypotheses::factory()->enValidation()->create(['filiale_id' => $this->filiale->getKey()]);

        $ligne = CascadeCalculee::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);

        $this->assertNotNull($ligne->getKey());
    }

    private function activer(JeuHypotheses $jeu): void
    {
        $valideur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        DB::statement(
            'UPDATE pilotage.jeu_hypotheses SET statut = ?, valide_par = ?, valide_at = ? WHERE id = ?',
            ['actif', $valideur->id, now(), $jeu->id]
        );
    }
}
