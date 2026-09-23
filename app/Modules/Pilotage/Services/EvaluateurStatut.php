<?php

namespace Modules\Pilotage\Services;

/**
 * RG-P17 — docs/calculs.md § 6, § 6.4 du CDC Pilocom. NOM IMPOSE. FONCTION
 * PURE : ne persiste rien, ne lit aucune table.
 *
 *   caRestant             = objectif_ca - ca_signe_a_date
 *   pipelineRequisRestant = pipeline_requis_total - ca_signe_a_date (AMB-L6-02)
 *   si pipeline_pondere >= caRestant                -> 'securise'
 *   sinon si pipeline_brut >= pipelineRequisRestant  -> 'vigilance'
 *   sinon                                            -> 'risque'
 *
 * Regle absolue : BRUT se compare au BRUT, PONDERE se compare a du chiffre
 * d'affaires. COMPARAISONS D'ENTIERS FCFA, EGALITE LARGE (>=) aux bornes
 * (docs/tests.md § 1).
 *
 * Rend le statut ET LA TRANSITION (ancien, nouveau) : cette derniere est le
 * POINT D'ACCROCHE DE L7 (ADR-L6-06) — pilotage.Jobs\CalculerSuiviPeriode
 * journalise chaque transition dans le canal applicatif 'pilotage', jamais
 * une notification (ADR-L6-06, pilotage n'emet AUCUN evenement).
 */
final class EvaluateurStatut
{
    /**
     * @return 'securise'|'vigilance'|'risque'
     */
    public function evaluer(int $objectifCa, int $caSigneADate, int $pipelineRequisTotal, int $pipelineBrut, int $pipelinePondere): string
    {
        $caRestant = $objectifCa - $caSigneADate;

        if ($pipelinePondere >= $caRestant) {
            return 'securise';
        }

        $pipelineRequisRestant = $pipelineRequisTotal - $caSigneADate;

        if ($pipelineBrut >= $pipelineRequisRestant) {
            return 'vigilance';
        }

        return 'risque';
    }

    /**
     * @return array{ancien: 'securise'|'vigilance'|'risque'|null, nouveau: 'securise'|'vigilance'|'risque'}
     */
    public function transition(
        ?string $ancienStatut,
        int $objectifCa,
        int $caSigneADate,
        int $pipelineRequisTotal,
        int $pipelineBrut,
        int $pipelinePondere,
    ): array {
        return [
            'ancien' => $ancienStatut,
            'nouveau' => $this->evaluer($objectifCa, $caSigneADate, $pipelineRequisTotal, $pipelineBrut, $pipelinePondere),
        ];
    }
}
