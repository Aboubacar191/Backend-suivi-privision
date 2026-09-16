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
    /**
     * BUG-L1-14 : chaque branche accorde ou n'accorde pas, mais ne renvoie
     * jamais un refus au nom de l'utilisateur — les roles s'UNISSENT
     * (RolesCumules), un `return` anticipe sur le premier role qui matche
     * empechait un cumul (ex. dg_filiale + dirigeant_groupe) d'atteindre la
     * branche qui l'aurait accepte. Voir docs/dette-bugs.md.
     */
    public function view(Utilisateur $utilisateur, ModuleFiliale $moduleFiliale): bool
    {
        if (RolesCumules::unRoleParmi($utilisateur, ['admin_groupe'])) {
            return true;
        }

        if (RolesCumules::unRoleParmi($utilisateur, ['commercial', 'responsable_commercial', 'dg_filiale'])
            && $utilisateur->filiale_id === $moduleFiliale->filiale_id) {
            return true;
        }

        if (RolesCumules::unRoleParmi($utilisateur, ['dirigeant_groupe'])) {
            // BUG-L1-01 (QA-L1, CA-14) : $moduleFiliale est une instance
            // TEMOIN non persistee (ModuleFilialeController::index()),
            // getKey() vaut donc NULL alors que objet_type ne l'est pas —
            // violation garantie de
            // core.journal_audit.chk_journal_audit_objet CHECK
            // ((objet_type IS NULL) = (objet_id IS NULL)). L'objet
            // REELLEMENT refuse ici est la filiale visee (son identifiant
            // est toujours connu, persiste ou non), pas la ligne
            // module_filiale qui peut ne pas exister. Meme convention que
            // Modules\Core\Http\Middleware\ContexteFiliale.
            if (VerifiePerimetre::dansLePerimetre($utilisateur, $moduleFiliale->filiale_id, 'contexte_filiale', $moduleFiliale->filiale_id)) {
                return true;
            }
        }

        return false;
    }

    public function gerer(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }
}
