<?php

namespace Modules\Core\Policies;

use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Core\Policies\Concerns\VerifiePerimetre;

/**
 * US-14, RGL1-02 — l'activation des modules releve de la structure et des
 * acces (« chaque filiale n'accede qu'aux produits qu'elle a achetes »),
 * donc de admin_groupe seul en ecriture, au meme titre que la structure
 * organisationnelle (groupe/filiale/equipe). La MATRICE du CDC § 6 ne cite
 * pas cette ressource explicitement : elle est traitee par analogie stricte
 * avec « groupe_filiales_equipes », la ligne la plus proche par nature
 * (structure, pas contenu commercial).
 */
class ModuleFilialePolicy
{
    public function view(Utilisateur $utilisateur, ModuleFiliale $moduleFiliale): bool
    {
        if (RolesCumules::unRoleParmi($utilisateur, ['admin_groupe'])) {
            return true;
        }

        if (RolesCumules::unRoleParmi($utilisateur, ['commercial', 'responsable_commercial', 'dg_filiale'])) {
            return $utilisateur->filiale_id === $moduleFiliale->filiale_id;
        }

        if (RolesCumules::unRoleParmi($utilisateur, ['dirigeant_groupe'])) {
            return VerifiePerimetre::dansLePerimetre($utilisateur, $moduleFiliale->filiale_id, ModuleFiliale::class, $moduleFiliale->getKey());
        }

        return false;
    }

    public function gerer(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }
}
