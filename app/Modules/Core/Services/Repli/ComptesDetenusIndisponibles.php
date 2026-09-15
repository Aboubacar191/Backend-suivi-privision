<?php

namespace Modules\Core\Services\Repli;

use Modules\Core\Contracts\FournisseurComptesDetenus;

/**
 * ARCHI-L1 § contrats_reportes.RG_23_et_EF_1_7 — repli PAR DEFAUT de L1, lie
 * dans CoreServiceProvider. suivi.affectation_compte (L3) n'existe pas
 * encore : Modules\Suivi remplacera cette liaison dans SuiviServiceProvider
 * quand la table existera.
 */
final class ComptesDetenusIndisponibles implements FournisseurComptesDetenus
{
    public function comptesDetenusPar(int $utilisateurId): ?int
    {
        return null;
    }
}
