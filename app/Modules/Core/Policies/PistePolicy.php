<?php

namespace Modules\Core\Policies;

use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * ARCHI-L2 § ADR-L2-02 — squelette impose, voir Modules\Core\Policies\TiersPolicy
 * pour le docbloc complet des invariants (GARDE 1, GARDE 2, monotonie).
 *
 * view() est recopiee A LA LETTRE de la forme exacte donnee par ADR-L2-02.
 *
 * AUCUNE methode delete/supprimer : la sortie est archive=true
 * (PistePolicy::archiver), jamais une suppression physique (RG-22).
 */
class PistePolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    /**
     * RG-06, CA-19, ADR-L1-11, ADR-L2-02 — forme exacte imposee.
     */
    public function view(Utilisateur $utilisateur, Piste $piste): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $piste->porteur_id === $utilisateur->id || $piste->estCoCommercial($utilisateur),
            'responsable_commercial' => $piste->releveDUneDesEquipes($utilisateur->equipeIdsDirigees()),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $piste->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($piste->filiale_id),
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

    public function update(Utilisateur $utilisateur, Piste $piste): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $piste->porteur_id === $utilisateur->id || $piste->estCoCommercial($utilisateur),
            'responsable_commercial' => $piste->releveDUneDesEquipes($utilisateur->equipeIdsDirigees()),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $piste->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * RG-13, RG-16 — Core\Services\TransitionStatutPiste.
     */
    public function changerStatut(Utilisateur $utilisateur, Piste $piste): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $piste->porteur_id === $utilisateur->id || $piste->estCoCommercial($utilisateur),
            'responsable_commercial' => $piste->releveDUneDesEquipes($utilisateur->equipeIdsDirigees()),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $piste->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * RG-02, EF-7.2, EF-7.6 — Core\Services\AffectationPiste. La
     * reaffectation reste un pouvoir de l'encadrement, pas du porteur
     * lui-meme (il ne s'auto-remplace pas) : PAS de branche 'commercial'.
     */
    public function changerPorteur(Utilisateur $utilisateur, Piste $piste): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'responsable_commercial' => $piste->releveDUneDesEquipes($utilisateur->equipeIdsDirigees()),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $piste->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }

    public function archiver(Utilisateur $utilisateur, Piste $piste): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $piste->porteur_id === $utilisateur->id || $piste->estCoCommercial($utilisateur),
            'responsable_commercial' => $piste->releveDUneDesEquipes($utilisateur->equipeIdsDirigees()),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $piste->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }
}
