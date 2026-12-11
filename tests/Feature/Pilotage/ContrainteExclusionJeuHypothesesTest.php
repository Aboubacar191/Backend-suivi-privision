<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Pilotage\Models\JeuHypotheses;
use Tests\TestCase;

/**
 * ADR-L6-02, RG-P14 — preuve, contre PostgreSQL reel, que la contrainte
 * d'exclusion ex_jeu_hypotheses_periode_active refuse REELLEMENT un
 * chevauchement de periodes actives (SQLSTATE 23P01), et l'accepte sur un
 * brouillon ou sur une autre filiale. CINQ CAS, tous contre PostgreSQL reel
 * (conventions.strategie_tests.test_de_RG_P14) : (a) deux actifs
 * chevauchants sur la meme filiale -> REFUSE ; (b) deux brouillons
 * chevauchants -> ACCEPTES ; (c) meme periode sur deux filiales -> ACCEPTEE ;
 * (d) periodes adjacentes non chevauchantes sur la meme filiale -> ACCEPTEES
 * (c'est le cas qu'un index unique naif casserait) ; (e) l'archivage du jeu
 * sortant PRECEDE l'activation du nouveau, dans la meme transaction.
 */
class ContrainteExclusionJeuHypothesesTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Filiale $autreFiliale;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->autreFiliale = Filiale::factory()->for($groupe)->create();
    }

    public function test_deux_jeux_actifs_a_periodes_chevauchantes_sur_la_meme_filiale_sont_refuses(): void
    {
        JeuHypotheses::factory()->actif()->create([
            'filiale_id' => $this->filiale->getKey(),
            'date_debut' => '2026-01-01',
            'date_fin' => '2026-06-30',
        ]);

        try {
            JeuHypotheses::factory()->actif()->create([
                'filiale_id' => $this->filiale->getKey(),
                'date_debut' => '2026-06-01',
                'date_fin' => '2026-12-31',
            ]);

            $this->fail('La contrainte d\'exclusion aurait du refuser le chevauchement.');
        } catch (QueryException $e) {
            $this->assertContains((string) $e->getCode(), ['23P01', '45000'], 'SQLSTATE attendu : 23P01 (PG) ou 45000 (trigger MySQL).');
            $this->assertStringContainsString('ex_jeu_hypotheses_periode_active', $e->getMessage());
        }
    }

    public function test_deux_jeux_brouillons_a_periodes_chevauchantes_sont_acceptes(): void
    {
        JeuHypotheses::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'brouillon',
            'date_debut' => '2026-01-01',
            'date_fin' => '2026-06-30',
        ]);

        $second = JeuHypotheses::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'brouillon',
            'date_debut' => '2026-06-01',
            'date_fin' => '2026-12-31',
        ]);

        $this->assertNotNull($second->getKey());
    }

    public function test_la_meme_periode_sur_deux_filiales_differentes_est_acceptee(): void
    {
        JeuHypotheses::factory()->actif()->create([
            'filiale_id' => $this->filiale->getKey(),
            'date_debut' => '2026-01-01',
            'date_fin' => '2026-06-30',
        ]);

        $second = JeuHypotheses::factory()->actif()->create([
            'filiale_id' => $this->autreFiliale->getKey(),
            'date_debut' => '2026-01-01',
            'date_fin' => '2026-06-30',
        ]);

        $this->assertNotNull($second->getKey());
    }

    /**
     * C'est le cas qu'un index unique naif « un seul actif par filiale »
     * casserait : RG-P14 dit « par filiale ET PAR PERIODE », deux jeux
     * actifs sur des periodes DISJOINTES sont legitimes (preparation d'une
     * periode a l'avance).
     */
    public function test_deux_jeux_actifs_a_periodes_adjacentes_non_chevauchantes_sont_acceptes(): void
    {
        JeuHypotheses::factory()->actif()->create([
            'filiale_id' => $this->filiale->getKey(),
            'date_debut' => '2026-01-01',
            'date_fin' => '2026-06-30',
        ]);

        $second = JeuHypotheses::factory()->actif()->create([
            'filiale_id' => $this->filiale->getKey(),
            'date_debut' => '2026-07-01',
            'date_fin' => '2026-12-31',
        ]);

        $this->assertNotNull($second->getKey());
    }

    /**
     * ADR-L6-02 : l'archivage du jeu sortant PRECEDE l'activation du
     * nouveau, dans la meme transaction — l'operation passe des lors que
     * l'ordre est respecte.
     */
    public function test_larchivage_du_jeu_sortant_puis_lactivation_du_nouveau_passent_dans_la_meme_transaction(): void
    {
        $ancien = JeuHypotheses::factory()->actif()->create([
            'filiale_id' => $this->filiale->getKey(),
            'date_debut' => '2026-01-01',
            'date_fin' => '2026-06-30',
        ]);

        DB::transaction(function () use ($ancien): void {
            $ancien->update(['statut' => 'archive']);

            JeuHypotheses::factory()->actif()->create([
                'filiale_id' => $this->filiale->getKey(),
                'date_debut' => '2026-01-01',
                'date_fin' => '2026-06-30',
            ]);
        });

        $ancien->refresh();

        $this->assertSame('archive', $ancien->statut);
        $this->assertSame(1, JeuHypotheses::query()->where('filiale_id', $this->filiale->getKey())->where('statut', 'actif')->count());
    }
}
