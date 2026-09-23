<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\JeuHypotheses;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * ADR-L6-05 (FAMILLE 1), EF-P6.6 — preuve, contre PostgreSQL reel, que le
 * trigger trg_jeu_hypotheses_gel refuse EN BASE toute modification des
 * colonnes gelees de pilotage.jeu_hypotheses des que le jeu a quitte
 * 'brouillon', et que LE GEL EST PAR COLONNE : statut, valide_par,
 * valide_at, updated_by et updated_at restent modifiables.
 *
 * ECRIT AVANT LE TRIGGER (conventions.strategie_tests) : le test de refus
 * est bloquant.
 */
class GelJeuHypothesesTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
    }

    /**
     * @return list<array{string}>
     */
    public static function statutsNonBrouillonProvider(): array
    {
        return [
            ['en_validation'],
            ['actif'],
            ['archive'],
        ];
    }

    #[DataProvider('statutsNonBrouillonProvider')]
    public function test_le_trigger_refuse_la_modification_de_objectif_ca_quand_le_jeu_nest_plus_brouillon(string $statut): void
    {
        $jeu = $this->creerJeu($statut);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_jeu_fige');

        DB::statement('UPDATE pilotage.jeu_hypotheses SET objectif_ca = ? WHERE id = ?', [999_000_000, $jeu->id]);
    }

    #[DataProvider('statutsNonBrouillonProvider')]
    public function test_le_trigger_refuse_la_modification_dune_date_quand_le_jeu_nest_plus_brouillon(string $statut): void
    {
        $jeu = $this->creerJeu($statut);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_jeu_fige');

        DB::statement('UPDATE pilotage.jeu_hypotheses SET date_fin = ? WHERE id = ?', ['2030-01-01', $jeu->id]);
    }

    #[DataProvider('statutsNonBrouillonProvider')]
    public function test_le_trigger_refuse_la_modification_dun_taux_quand_le_jeu_nest_plus_brouillon(string $statut): void
    {
        $jeu = $this->creerJeu($statut);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_jeu_fige');

        DB::statement('UPDATE pilotage.jeu_hypotheses SET taux_closing = ? WHERE id = ?', ['0.4000', $jeu->id]);
    }

    public function test_le_trigger_accepte_la_modification_de_statut_et_valide_par_sur_un_jeu_en_validation(): void
    {
        $jeu = $this->creerJeu('en_validation');
        $valideur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        DB::statement(
            'UPDATE pilotage.jeu_hypotheses SET statut = ?, valide_par = ?, valide_at = ? WHERE id = ?',
            ['actif', $valideur->id, now(), $jeu->id]
        );

        $jeu->refresh();

        $this->assertSame('actif', $jeu->statut);
        $this->assertSame($valideur->id, $jeu->valide_par);
    }

    private function creerJeu(string $statut): JeuHypotheses
    {
        if ($statut === 'brouillon') {
            return JeuHypotheses::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        }

        return JeuHypotheses::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => $statut,
            'valide_par' => Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()])->id,
            'valide_at' => now(),
        ]);
    }
}
