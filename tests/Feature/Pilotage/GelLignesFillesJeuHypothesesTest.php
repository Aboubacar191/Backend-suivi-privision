<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\HypotheseLigne;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\RepartitionCommercial;
use Modules\Pilotage\Models\RepartitionMensuelle;
use Tests\TestCase;

/**
 * ADR-L6-05 (FAMILLE 2), ADR-L6-04 — preuve, contre PostgreSQL reel, que
 * trg_hypothese_ligne_gel, trg_repartition_mensuelle_gel et
 * trg_repartition_commercial_gel refusent TOUTE operation
 * (INSERT/UPDATE/DELETE) sur les trois tables filles de
 * pilotage_jeu_hypotheses des que le jeu parent n'est plus 'brouillon'.
 * C'est ce qui rend vraie l'unique derogation de suppression
 * d'AgregatJeuHypotheses SANS avoir a faire confiance au service.
 */
class GelLignesFillesJeuHypothesesTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
    }

    public function test_le_trigger_refuse_linsert_sur_hypothese_ligne_dun_jeu_actif(): void
    {
        $jeu = $this->creerJeuActif();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_jeu_fige');

        HypotheseLigne::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);
    }

    public function test_le_trigger_refuse_lupdate_sur_hypothese_ligne_dun_jeu_actif(): void
    {
        $jeu = $this->creerJeuBrouillon();
        $ligne = HypotheseLigne::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);
        $this->activer($jeu);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_jeu_fige');

        DB::statement('UPDATE pilotage_hypothese_ligne SET ticket_moyen = ? WHERE id = ?', [20_000_000, $ligne->id]);
    }

    public function test_le_trigger_refuse_le_delete_sur_hypothese_ligne_dun_jeu_actif(): void
    {
        $jeu = $this->creerJeuBrouillon();
        $ligne = HypotheseLigne::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);
        $this->activer($jeu);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_jeu_fige');

        DB::statement('DELETE FROM pilotage_hypothese_ligne WHERE id = ?', [$ligne->id]);
    }

    public function test_le_trigger_refuse_linsert_sur_repartition_mensuelle_dun_jeu_actif(): void
    {
        $jeu = $this->creerJeuActif();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_jeu_fige');

        RepartitionMensuelle::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);
    }

    public function test_le_trigger_refuse_lupdate_sur_repartition_mensuelle_dun_jeu_actif(): void
    {
        $jeu = $this->creerJeuBrouillon();
        $poids = RepartitionMensuelle::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);
        $this->activer($jeu);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_jeu_fige');

        DB::statement('UPDATE pilotage_repartition_mensuelle SET poids = ? WHERE id = ?', ['0.1000', $poids->id]);
    }

    public function test_le_trigger_refuse_le_delete_sur_repartition_mensuelle_dun_jeu_actif(): void
    {
        $jeu = $this->creerJeuBrouillon();
        $poids = RepartitionMensuelle::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);
        $this->activer($jeu);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_jeu_fige');

        DB::statement('DELETE FROM pilotage_repartition_mensuelle WHERE id = ?', [$poids->id]);
    }

    public function test_le_trigger_refuse_linsert_sur_repartition_commercial_dun_jeu_actif(): void
    {
        $jeu = $this->creerJeuActif();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_jeu_fige');

        RepartitionCommercial::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);
    }

    public function test_le_trigger_refuse_lupdate_sur_repartition_commercial_dun_jeu_actif(): void
    {
        $jeu = $this->creerJeuBrouillon();
        $part = RepartitionCommercial::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);
        $this->activer($jeu);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_jeu_fige');

        DB::statement('UPDATE pilotage_repartition_commercial SET part = ? WHERE id = ?', ['0.3000', $part->id]);
    }

    public function test_le_trigger_refuse_le_delete_sur_repartition_commercial_dun_jeu_actif(): void
    {
        $jeu = $this->creerJeuBrouillon();
        $part = RepartitionCommercial::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);
        $this->activer($jeu);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_jeu_fige');

        DB::statement('DELETE FROM pilotage_repartition_commercial WHERE id = ?', [$part->id]);
    }

    public function test_le_trigger_accepte_linsert_sur_les_trois_tables_dun_jeu_brouillon(): void
    {
        $jeu = $this->creerJeuBrouillon();

        $ligne = HypotheseLigne::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);
        $poids = RepartitionMensuelle::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);
        $part = RepartitionCommercial::factory()->create(['filiale_id' => $this->filiale->getKey(), 'jeu_id' => $jeu->id]);

        $this->assertNotNull($ligne->getKey());
        $this->assertNotNull($poids->getKey());
        $this->assertNotNull($part->getKey());
    }

    private function creerJeuBrouillon(): JeuHypotheses
    {
        return JeuHypotheses::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    private function creerJeuActif(): JeuHypotheses
    {
        return JeuHypotheses::factory()->actif()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    private function activer(JeuHypotheses $jeu): void
    {
        $valideur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        DB::statement(
            'UPDATE pilotage_jeu_hypotheses SET statut = ?, valide_par = ?, valide_at = ? WHERE id = ?',
            ['actif', $valideur->id, now(), $jeu->id]
        );
    }
}
