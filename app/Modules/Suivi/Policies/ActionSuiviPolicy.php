<?php

namespace Modules\Suivi\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Suivi\Models\ActionSuivi;

/**
 * ARCHI-L3 § ADR-L3-06 — squelette IMPOSE, sans amenagement. Predicats
 * ActionSuivi::accessibleParCommercial() / ::releveDeLequipe() portent
 * l'UNION du rattachement personnel et de l'acces au parent (piste ou
 * affectation, tous deux nullables — AMB-L3-03).
 */
class ActionSuiviPolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    public function view(Utilisateur $utilisateur, ActionSuivi $action): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $action->accessibleParCommercial($utilisateur),
            'responsable_commercial' => $action->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $action->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($action->filiale_id),
            'admin_groupe' => false,
            default => false,
        });
    }

    public function create(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale' => true,
            default => false,
        });
    }

    /**
     * Report, realisation, annulation : meme perimetre d'ecriture, sans
     * 'dirigeant_groupe' (RG-06, RG-P01).
     */
    public function update(Utilisateur $utilisateur, ActionSuivi $action): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $action->accessibleParCommercial($utilisateur),
            'responsable_commercial' => $action->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $action->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }
}
