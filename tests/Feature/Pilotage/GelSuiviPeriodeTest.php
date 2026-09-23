<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\SuiviPeriode;
use Tests\TestCase;

/**
 * ADR-L6-05 (FAMILLE 4), RG-P20, ET-P04 — preuve, contre PostgreSQL reel,
 * que trg_suivi_periode_gel refuse TOUT DELETE SANS CONDITION (la table est
 * en UPSERT SEUL) et refuse INSERT/UPDATE lorsque le jeu parent est
 * 'archive'. Elle reste ecrivable (upsert) tant que le jeu est 'brouillon',
 * 'en_validation' ou 'actif'.
 */
class GelSuiviPeriodeTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
    }

    public function test_le_trigger_refuse_tout_delete_meme_sur_un_jeu_actif(): void
    {
        $jeu = JeuHypotheses::factory()->actif()->create(['filiale_id' => $this->filiale->getKey()]);
        $ligne = SuiviPeriode::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_periode_archivee');

        DB::statement('DELETE FROM pilotage.suivi_periode WHERE id = ?', [$ligne->id]);
    }

    public function test_le_trigger_refuse_tout_delete_sur_un_jeu_brouillon(): void
    {
        $jeu = JeuHypotheses::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $ligne = SuiviPeriode::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_periode_archivee');

        DB::statement('DELETE FROM pilotage.suivi_periode WHERE id = ?', [$ligne->id]);
    }

    public function test_le_trigger_refuse_linsert_sur_un_jeu_archive(): void
    {
        $jeu = JeuHypotheses::factory()->archive()->create(['filiale_id' => $this->filiale->getKey()]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_periode_archivee');

        SuiviPeriode::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);
    }

    public function test_le_trigger_refuse_lupdate_sur_un_jeu_archive(): void
    {
        $jeu = JeuHypotheses::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $ligne = SuiviPeriode::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);
        $this->archiver($jeu);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_periode_archivee');

        DB::statement('UPDATE pilotage.suivi_periode SET ca_signe = ? WHERE id = ?', [1_000_000, $ligne->id]);
    }

    public function test_le_trigger_accepte_lupsert_sur_un_jeu_actif(): void
    {
        $jeu = JeuHypotheses::factory()->actif()->create(['filiale_id' => $this->filiale->getKey()]);

        $ligne = SuiviPeriode::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);

        DB::statement('UPDATE pilotage.suivi_periode SET ca_signe = ? WHERE id = ?', [2_000_000, $ligne->id]);

        $ligne->refresh();

        $this->assertSame(2_000_000, $ligne->ca_signe);
    }

    private function archiver(JeuHypotheses $jeu): void
    {
        $valideur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        DB::statement(
            'UPDATE pilotage.jeu_hypotheses SET statut = ?, valide_par = ?, valide_at = ? WHERE id = ?',
            ['archive', $valideur->id, now(), $jeu->id]
        );
    }
}
