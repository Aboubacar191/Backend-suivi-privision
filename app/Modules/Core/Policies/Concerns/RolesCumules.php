<?php

namespace Modules\Core\Policies\Concerns;

use Closure;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L1 § conventions.correction_du_pseudo_code_des_policies et
 * conventions.roles_cumules — EC-03.
 *
 * docs/securite-droits.md § 3 ecrit `match ($u->role)`. core_utilisateur N'A
 * PAS de colonne role (les roles vivent dans les tables spatie) : ce
 * pseudo-code lirait null et fermerait TOUTE Policy. Aucune Policy de ce
 * module ne lit $u->role : toutes passent par unAuMoins().
 *
 * Les droits s'UNISSENT, ils ne s'intersectent pas (cas limite n.7 de
 * SPEC-L1 : admin_groupe + dirigeant_groupe). Implemente comme une CLASSE
 * finale a methode statique, et non comme un trait PHP : un appel statique
 * direct sur le nom d'un trait (Trait::methode()) est deprecie depuis
 * PHP 8.3, precisement la syntaxe d'appel imposee par le contrat
 * (`RolesCumules::unAuMoins(...)`). Le comportement documente est respecte
 * a la lettre ; seule la mecanique PHP sous-jacente differe d'un trait.
 */
final class RolesCumules
{
    private function __construct() {}

    /**
     * Rend true des qu'AU MOINS UN role porte par l'utilisateur satisfait le
     * predicat. Un compte sans role ne satisfait jamais rien (default
     * implicite : boucle vide -> false).
     */
    public static function unAuMoins(Utilisateur $utilisateur, Closure $verifie): bool
    {
        foreach ($utilisateur->getRoleNames() as $role) {
            if ($verifie((string) $role)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Raccourci frequent : au moins un des roles listes est porte par
     * l'utilisateur.
     *
     * @param  list<string>  $roles
     */
    public static function unRoleParmi(Utilisateur $utilisateur, array $roles): bool
    {
        return self::unAuMoins($utilisateur, fn (string $role): bool => in_array($role, $roles, true));
    }

    /**
     * Vrai si l'utilisateur porte EXACTEMENT ce role, aucun autre — ni de
     * plus, ni de moins. Sert aux restrictions qui doivent refuser tout
     * cumul (mission du 14/10/2026 : un responsable_commercial ne peut
     * creer/desactiver qu'un compte qui ne porte QUE le role commercial —
     * UtilisateurPolicy::update()/desactiver(),
     * ServiceCompteUtilisateur).
     */
    public static function porteUniquement(Utilisateur $utilisateur, string $role): bool
    {
        return $utilisateur->hasRole($role) && $utilisateur->roles->count() === 1;
    }
}
