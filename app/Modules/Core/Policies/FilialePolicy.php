<?php

namespace Modules\Core\Policies;

use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Core\Policies\Concerns\VerifiePerimetre;

/**
 * ARCHI-L1 § matrice_droits_L1.groupe_filiales_equipes — meme ligne que
 * GroupePolicy : L pour les cinq roles (avec restriction de perimetre pour
 * les roles concernes), C L M A pour admin_groupe seul.
 */
class FilialePolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, [
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe',
        ]);
    }

    public function view(Utilisateur $utilisateur, Filiale $filiale): bool
    {
        if (RolesCumules::unRoleParmi($utilisateur, ['admin_groupe'])) {
            return true;
        }

        if (RolesCumules::unRoleParmi($utilisateur, ['commercial', 'responsable_commercial', 'dg_filiale'])) {
            return $utilisateur->filiale_id === $filiale->getKey();
        }

        if (RolesCumules::unRoleParmi($utilisateur, ['dirigeant_groupe'])) {
            return VerifiePerimetre::dansLePerimetre($utilisateur, $filiale->getKey(), Filiale::class, $filiale->getKey());
        }

        return false;
    }

    public function create(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }

    public function update(Utilisateur $utilisateur, Filiale $filiale): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }

    public function archiver(Utilisateur $utilisateur, Filiale $filiale): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }
}
