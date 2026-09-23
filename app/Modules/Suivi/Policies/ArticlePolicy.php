<?php

namespace Modules\Suivi\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Suivi\Models\Article;

/**
 * ARCHI-L4 § ADR-L4-08 — squelette IMPOSE, sans amenagement
 * (ARCHI-L1-ADDENDUM). Catalogue de nature COMMERCIALE (il porte
 * prix_plancher et prix_revient, la marge de la filiale) : un compte
 * admin_groupe SEUL obtient l'ensemble vide par le Global Scope.
 *
 * viewAny() EST GRANTED LARGEMENT (y compris admin_groupe) — API-L4 GET
 * /suivi/articles : « UN COMPTE admin_groupe SEUL OBTIENT UNE PAGE VIDE, et
 * c'est voulu ». Une page vide (200) est le comportement voulu, jamais un
 * 403 : le Global Scope, pas la Policy, ferme le contenu commercial.
 *
 * create()/update() SONT RESERVES AUX ROLES QUI PORTENT LA MARGE
 * (responsable_commercial, dg_filiale) : 'commercial' => false — un
 * commercial ne fixe pas les bornes qui controleront ses propres remises
 * (RG-31). AUCUNE branche 'dirigeant_groupe' (RG-06, methode d'ECRITURE).
 * 'admin_groupe' => false.
 */
class ArticlePolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    public function create(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => false,
            'responsable_commercial' => true,
            'dg_filiale' => true,
            'admin_groupe' => false,
            default => false,
        });
    }

    public function update(Utilisateur $utilisateur, Article $article): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => false,
            'responsable_commercial' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $article->filiale_id,
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $article->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }
}
