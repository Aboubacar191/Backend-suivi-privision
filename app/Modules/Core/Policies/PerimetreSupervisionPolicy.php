<?php

namespace Modules\Core\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * ARCHI-L1 § matrice_droits_L1.perimetres_de_supervision (CDC § 6). commercial,
 * responsable_commercial, dg_filiale : — . dirigeant_groupe : L (le sien
 * uniquement). admin_groupe : C L M A.
 */
class PerimetreSupervisionPolicy
{
    /**
     * Voir le perimetre de $cible : admin_groupe toujours, dirigeant_groupe
     * seulement le sien (RG-06 : « un dirigeant groupe consulte uniquement
     * les filiales de son perimetre »).
     */
    public function voir(Utilisateur $utilisateur, Utilisateur $cible): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'admin_groupe' => true,
            'dirigeant_groupe' => $utilisateur->getKey() === $cible->getKey(),
            default => false,
        });
    }

    /**
     * RG-06 — « toute modification de perimetre est reservee a
     * l'administrateur groupe et journalisee. »
     */
    public function gerer(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }
}
