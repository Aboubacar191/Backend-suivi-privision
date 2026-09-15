<?php

namespace Modules\Core\Policies;

use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * ARCHI-L1 § matrice_droits_L1.groupe_filiales_equipes (CDC § 6, recopiee
 * telle quelle). Ligne « groupe_filiales_equipes » : L pour les cinq roles,
 * C L M A reserve a admin_groupe (« dg_filiale NE CREE PAS d'equipe ni
 * d'utilisateur : lecture seule », consequence explicite de la matrice).
 */
class GroupePolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, [
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe',
        ]);
    }

    public function view(Utilisateur $utilisateur, Groupe $groupe): bool
    {
        return $this->viewAny($utilisateur);
    }

    public function create(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }

    public function update(Utilisateur $utilisateur, Groupe $groupe): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }

    public function archiver(Utilisateur $utilisateur, Groupe $groupe): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }
}
