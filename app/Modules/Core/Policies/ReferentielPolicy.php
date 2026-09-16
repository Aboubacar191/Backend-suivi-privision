<?php

namespace Modules\Core\Policies;

use Modules\Core\Models\Referentiel;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Core\Policies\Concerns\VerifiePerimetre;

/**
 * ADR-L1-06 — UNE seule Policy, enregistree cinq fois dans
 * CoreServiceProvider (une par modele de referentiel). ARCHI-L1 §
 * matrice_droits_L1.parametrage_filiale_les_cinq_referentiels (CDC § 6) :
 * commercial L, responsable_commercial C L M, dg_filiale C L M,
 * dirigeant_groupe L (perimetre), admin_groupe C L M — PAS de A : un
 * referentiel ne s'archive pas, il se desactive (CA-24, RG-18).
 */
class ReferentielPolicy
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
    public function view(Utilisateur $utilisateur, Referentiel $referentiel): bool
    {
        if (RolesCumules::unRoleParmi($utilisateur, ['admin_groupe'])) {
            return true;
        }

        if (RolesCumules::unRoleParmi($utilisateur, ['commercial', 'responsable_commercial', 'dg_filiale'])
            && $utilisateur->filiale_id === $referentiel->filiale_id) {
            return true;
        }

        if (RolesCumules::unRoleParmi($utilisateur, ['dirigeant_groupe'])
            && VerifiePerimetre::dansLePerimetre($utilisateur, $referentiel->filiale_id, $referentiel::class, $referentiel->getKey())) {
            return true;
        }

        return false;
    }

    /**
     * CA-23 — creer un element du referentiel : responsable_commercial et
     * dg_filiale (leur propre filiale), admin_groupe (toute filiale, la
     * filiale cible etant fournie explicitement puisqu'il n'en a pas). PAS
     * commercial (L seule), PAS dirigeant_groupe (L seule).
     */
    public function create(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['responsable_commercial', 'dg_filiale', 'admin_groupe']);
    }

    /**
     * Couvre modification, reordonnancement (ordre) et desactivation
     * (actif=false) : les trois sont des UPDATE au sens de la matrice
     * (colonne M), aucune n'est une suppression physique (CA-24).
     */
    public function update(Utilisateur $utilisateur, Referentiel $referentiel): bool
    {
        if (RolesCumules::unRoleParmi($utilisateur, ['admin_groupe'])) {
            return true;
        }

        return RolesCumules::unRoleParmi($utilisateur, ['responsable_commercial', 'dg_filiale'])
            && $utilisateur->filiale_id === $referentiel->filiale_id;
    }
}
