<?php

namespace Modules\Core\Policies;

use Modules\Core\Models\Equipe;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Core\Policies\Concerns\VerifiePerimetre;

/**
 * ARCHI-L1 § matrice_droits_L1.groupe_filiales_equipes — dg_filiale lit,
 * jamais ne cree/modifie/archive (consequence explicite « contre-intuitive »
 * de la matrice). Seul admin_groupe a C L M A.
 */
class EquipePolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, [
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe',
        ]);
    }

    /**
     * BUG-L1-14 : chaque branche accorde ou n'accorde pas, jamais de
     * `return` anticipe au nom d'un role qui matche seul — les roles
     * s'UNISSENT (RolesCumules). Voir docs/dette-bugs.md.
     */
    public function view(Utilisateur $utilisateur, Equipe $equipe): bool
    {
        if (RolesCumules::unRoleParmi($utilisateur, ['admin_groupe'])) {
            return true;
        }

        if (RolesCumules::unRoleParmi($utilisateur, ['commercial', 'responsable_commercial', 'dg_filiale'])
            && $utilisateur->filiale_id === $equipe->filiale_id) {
            return true;
        }

        if (RolesCumules::unRoleParmi($utilisateur, ['dirigeant_groupe'])
            && VerifiePerimetre::dansLePerimetre($utilisateur, $equipe->filiale_id, Equipe::class, $equipe->getKey())) {
            return true;
        }

        return false;
    }

    public function create(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }

    public function update(Utilisateur $utilisateur, Equipe $equipe): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }

    public function archiver(Utilisateur $utilisateur, Equipe $equipe): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }
}
