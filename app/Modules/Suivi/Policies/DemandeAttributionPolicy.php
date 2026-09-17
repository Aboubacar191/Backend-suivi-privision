<?php

namespace Modules\Suivi\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Suivi\Models\DemandeAttribution;

/**
 * ARCHI-L3 § ADR-L3-06 — squelette IMPOSE, sans amenagement.
 *
 * « Un demandeur ne decide jamais de sa propre demande » : cette
 * verification depend de l'ETAT de l'objet (decideur_id), pas du role — elle
 * vit dans Suivi\Services\DemandeAttribution, PAS ICI, sinon elle
 * introduirait du flot de controle supplementaire dans un fichier de Policy
 * (GARDE 1).
 */
class DemandeAttributionPolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    /**
     * Le demandeur voit la sienne ; responsable_commercial et dg_filiale
     * voient la file de leur perimetre.
     */
    public function view(Utilisateur $utilisateur, DemandeAttribution $demande): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $demande->demandeur_id === $utilisateur->id,
            'responsable_commercial' => $demande->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $demande->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($demande->filiale_id),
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
     * Approuver/refuser : reserve a l'encadrement du perimetre (le
     * demandeur decide via ce meme droit s'il porte aussi ce role, mais le
     * SERVICE lui refuse alors sa propre demande — voir docblock de classe).
     */
    public function decider(Utilisateur $utilisateur, DemandeAttribution $demande): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'responsable_commercial' => $demande->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $demande->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }
}
