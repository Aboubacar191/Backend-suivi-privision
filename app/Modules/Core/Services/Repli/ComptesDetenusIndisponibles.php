<?php

namespace Modules\Core\Services\Repli;

use Modules\Core\Contracts\FournisseurComptesDetenus;

/**
 * ARCHI-L1 § contrats_reportes.RG_23_et_EF_1_7 — repli PAR DEFAUT de L1, lie
 * dans CoreServiceProvider. suivi_affectation_compte (L3) n'existe pas
 * encore : Modules\Suivi remplacera cette liaison dans SuiviServiceProvider
 * quand la table existera.
 */
final class ComptesDetenusIndisponibles implements FournisseurComptesDetenus
{
    public function comptesDetenusPar(int $utilisateurId): ?int
    {
        return null;
    }

    public function estTitulaireActuel(int $utilisateurId, int $tiersId): ?bool
    {
        return null;
    }

    public function estDetenuParEquipe(int $equipeId, int $tiersId): ?bool
    {
        return null;
    }
}
