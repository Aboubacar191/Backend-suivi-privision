<?php

namespace Modules\Core\Services\Resultats;

/**
 * ARCHI-L1 § contrats_reportes.RG_23_et_EF_1_7, ADR-L1-07.
 *
 * Un booleen aurait force a choisir entre autoriser et bloquer. Cet enum dit
 * la troisieme chose, qui est la verite quand un fournisseur ne peut pas se
 * prononcer (L1, avant que core.piste et suivi.affectation_compte existent).
 */
enum EtatVerification: string
{
    case Conforme = 'conforme';
    case Bloquant = 'bloquant';
    case Indetermine = 'indetermine';
}
