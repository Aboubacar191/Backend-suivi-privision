<?php

namespace Tests\Unit\Pilotage;

use Modules\Pilotage\Services\EvaluateurStatut;
use Tests\TestCase;

/**
 * RG-P17 — docs/calculs.md § 6, docs/tests.md § 1 (« les trois branches, et
 * l'egalite stricte aux bornes »). FONCTION PURE, comparaisons d'ENTIERS
 * FCFA, EGALITE LARGE aux bornes (>=) : brut se compare au brut, pondere se
 * compare a du chiffre d'affaires.
 *
 *   caRestant             = objectif_ca - ca_signe_a_date
 *   pipelineRequisRestant = pipeline_requis_total - ca_signe_a_date
 *   si pipeline_pondere >= caRestant                -> securise
 *   sinon si pipeline_brut >= pipelineRequisRestant  -> vigilance
 *   sinon                                            -> risque
 */
class EvaluateurStatutTest extends TestCase
{
    private EvaluateurStatut $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new EvaluateurStatut;
    }

    public function test_pipeline_pondere_strictement_superieur_a_ca_restant_rend_securise(): void
    {
        $statut = $this->service->evaluer(
            objectifCa: 1_000,
            caSigneADate: 0,
            pipelineRequisTotal: 1_000,
            pipelineBrut: 500,
            pipelinePondere: 1_001,
        );

        $this->assertSame('securise', $statut);
    }

    public function test_pipeline_pondere_egal_a_ca_restant_rend_securise(): void
    {
        $statut = $this->service->evaluer(
            objectifCa: 1_000,
            caSigneADate: 0,
            pipelineRequisTotal: 1_000,
            pipelineBrut: 0,
            pipelinePondere: 1_000,
        );

        $this->assertSame('securise', $statut);
    }

    public function test_pipeline_pondere_strictement_inferieur_puis_pipeline_brut_strictement_superieur_rend_vigilance(): void
    {
        $statut = $this->service->evaluer(
            objectifCa: 1_000,
            caSigneADate: 0,
            pipelineRequisTotal: 1_000,
            pipelineBrut: 1_001,
            pipelinePondere: 999,
        );

        $this->assertSame('vigilance', $statut);
    }

    public function test_pipeline_brut_egal_au_pipeline_requis_restant_rend_vigilance(): void
    {
        $statut = $this->service->evaluer(
            objectifCa: 1_000,
            caSigneADate: 0,
            pipelineRequisTotal: 1_000,
            pipelineBrut: 1_000,
            pipelinePondere: 999,
        );

        $this->assertSame('vigilance', $statut);
    }

    public function test_pipeline_brut_strictement_inferieur_rend_risque(): void
    {
        $statut = $this->service->evaluer(
            objectifCa: 1_000,
            caSigneADate: 0,
            pipelineRequisTotal: 1_000,
            pipelineBrut: 999,
            pipelinePondere: 999,
        );

        $this->assertSame('risque', $statut);
    }

    public function test_lobjectif_deja_signe_rend_securise_meme_sans_pipeline(): void
    {
        $statut = $this->service->evaluer(
            objectifCa: 1_000,
            caSigneADate: 1_000,
            pipelineRequisTotal: 1_000,
            pipelineBrut: 0,
            pipelinePondere: 0,
        );

        $this->assertSame('securise', $statut);
    }

    public function test_transition_rend_lancien_et_le_nouveau_statut(): void
    {
        $transition = $this->service->transition(
            ancienStatut: 'securise',
            objectifCa: 1_000,
            caSigneADate: 0,
            pipelineRequisTotal: 1_000,
            pipelineBrut: 999,
            pipelinePondere: 999,
        );

        $this->assertSame(['ancien' => 'securise', 'nouveau' => 'risque'], $transition);
    }

    public function test_transition_sans_ancien_statut_rend_null_pour_lancien(): void
    {
        $transition = $this->service->transition(
            ancienStatut: null,
            objectifCa: 1_000,
            caSigneADate: 0,
            pipelineRequisTotal: 1_000,
            pipelineBrut: 1_001,
            pipelinePondere: 1_001,
        );

        $this->assertSame(['ancien' => null, 'nouveau' => 'securise'], $transition);
    }
}
