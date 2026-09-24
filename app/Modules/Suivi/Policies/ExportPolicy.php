<?php

namespace Modules\Suivi\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * ARCHI-L7 § structure_des_services_de_L7 (suivi), x-exports — enregistree
 * sur la classe de SERVICE Modules\Suivi\Services\ExportListe (Gate::
 * policy(), meme patron que Modules\Suivi\Policies\TableauDeBordPolicy et
 * Modules\Suivi\Policies\ChargePortefeuillePolicy) : aucun modele Eloquent
 * dedie n'existe pour un export, qui n'autorise pas UNE ligne mais TOUT UN
 * ECRAN.
 *
 * docs/securite-droits.md ligne 129 — « Exports et API suivent exactement
 * les memes filtres que les ecrans » (ET-06) : CHAQUE METHODE RECOPIE DONC
 * A LA LETTRE LE viewAny() DE L'ENTITE EXPORTEE (TiersPolicy, PistePolicy,
 * ActivitePolicy, ActionSuiviPolicy, DevisPolicy), jamais une restriction
 * inventee. Les cinq recopies sont IDENTIQUES parce que les cinq viewAny()
 * source le sont deja dans ce projet (tous les roles commerciaux, admin_
 * groupe compris — le vide qu'il observe ensuite vient du Global Scope, pas
 * d'un refus) : un compte SANS AUCUN role commercial (RolesCumules::
 * unAuMoins rend false sur une boucle vide) est le seul cas negatif possible
 * ici, et c'est celui que prouve tests/Feature/Suivi/ExportsHttpTest.php.
 */
class ExportPolicy
{
    public function prospects(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    public function pistes(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    public function activites(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    public function actions(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    public function devis(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }
}
