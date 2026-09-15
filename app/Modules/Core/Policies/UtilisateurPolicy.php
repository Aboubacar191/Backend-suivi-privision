<?php

namespace Modules\Core\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * ARCHI-L1 § matrice_droits_L1.utilisateurs_et_roles (CDC § 6, recopiee).
 * commercial : — . responsable_commercial : L (son equipe). dg_filiale :
 * L (sa filiale). dirigeant_groupe : — (AUCUN acces, meme dans son
 * perimetre — consequence explicite, contre-intuitive). admin_groupe :
 * C L M A.
 *
 * Le tiret d'admin_groupe n'existe pas sur cette ligne : il a bien tous les
 * droits. C'est CA-19 qui porte l'absence d'octroi sur le CONTENU
 * COMMERCIAL (tiers, piste, devis...), une ligne differente de la matrice,
 * hors perimetre de cette Policy (L2).
 */
class UtilisateurPolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'admin_groupe', 'dg_filiale' => true,
            'responsable_commercial' => $utilisateur->equipe_id !== null,
            default => false,
        });
    }

    public function view(Utilisateur $utilisateur, Utilisateur $cible): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'admin_groupe' => true,
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $cible->filiale_id,
            'responsable_commercial' => $utilisateur->equipe_id !== null && $utilisateur->equipe_id === $cible->equipe_id,
            default => false,
        });
    }

    public function create(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }

    public function update(Utilisateur $utilisateur, Utilisateur $cible): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }

    /**
     * RG-23 — la desactivation elle-meme (actif=false) reste reservee a
     * admin_groupe, comme le reste de la gestion des comptes.
     */
    public function desactiver(Utilisateur $utilisateur, Utilisateur $cible): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }

    /**
     * ARCHI-L1 § filtres_cumules.filtre_3_role._consequences_a_ne_pas_deviner
     * — « dirigeant_groupe lit SON perimetre et seulement le sien :
     * GET /utilisateurs/{id}/perimetre est autorise si {id} est lui-meme,
     * 403 sinon. »
     */
    public function voirPerimetre(Utilisateur $utilisateur, Utilisateur $cible): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'admin_groupe' => true,
            'dirigeant_groupe' => $utilisateur->getKey() === $cible->getKey(),
            default => false,
        });
    }

    public function gererPerimetre(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }
}
