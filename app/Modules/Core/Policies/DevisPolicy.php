<?php

namespace Modules\Core\Policies;

use Modules\Core\Models\Devis;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * ARCHI-L2 § ADR-L2-02 — squelette impose, voir Modules\Core\Policies\TiersPolicy
 * pour le docbloc complet des invariants (GARDE 1, GARDE 2, monotonie).
 *
 * Un devis n'a pas de porteur propre : son acces se DERIVE ENTIEREMENT de sa
 * piste (Devis::appartientA/releveDeLequipe, piste_id NOT NULL).
 *
 * AUCUNE methode delete/supprimer : la sortie est un STATUT ('refuse',
 * 'expire', 'remplace'), jamais une suppression physique (RG-22).
 */
class DevisPolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    public function view(Utilisateur $utilisateur, Devis $devis): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $devis->appartientA($utilisateur),
            'responsable_commercial' => $devis->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $devis->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($devis->filiale_id),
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

    public function update(Utilisateur $utilisateur, Devis $devis): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $devis->appartientA($utilisateur),
            'responsable_commercial' => $devis->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $devis->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * RG-13, Core\Services\EmissionDevis — publie DevisEmis (ADR-L2-01).
     */
    public function emettre(Utilisateur $utilisateur, Devis $devis): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $devis->appartientA($utilisateur),
            'responsable_commercial' => $devis->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $devis->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * RG-16, Core\Services\ReponseDevis — publie DevisAccepte quand
     * reponse='accepte' (ADR-L2-01).
     */
    public function repondre(Utilisateur $utilisateur, Devis $devis): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $devis->appartientA($utilisateur),
            'responsable_commercial' => $devis->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $devis->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }
}
