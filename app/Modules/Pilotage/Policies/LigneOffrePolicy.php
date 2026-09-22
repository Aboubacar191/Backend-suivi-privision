<?php

namespace Modules\Pilotage\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Pilotage\Models\LigneOffre;

/**
 * ARCHI-L5 § ADR-L5-07 — squelette IMPOSE, sans amenagement. Famille
 * PARAMETRAGE (pas de porteur : la ligne d'offre appartient a la filiale).
 *
 * Matrice CDC Pilocom § 9 : commercial L SEULEMENT (aucune branche
 * 'commercial' en ECRITURE) ; admin_groupe porte un TIRET (une ligne
 * d'offre est une regle commerciale, pas une donnee d'administration —
 * conventions.nature_de_cloisonnement_des_onze_tables_de_L5).
 *
 * AUCUNE methode delete/supprimer (EF-P2.4) : la sortie est actif=false,
 * couverte par update().
 */
class LigneOffrePolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    public function view(Utilisateur $utilisateur, LigneOffre $ligneOffre): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $ligneOffre->filiale_id,
            'responsable_commercial' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $ligneOffre->filiale_id,
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $ligneOffre->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($ligneOffre->filiale_id),
            'admin_groupe' => false,
            default => false,
        });
    }

    public function create(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'responsable_commercial', 'dg_filiale' => true,
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * Couvre modification et desactivation (actif=false, EF-P2.4).
     */
    public function update(Utilisateur $utilisateur, LigneOffre $ligneOffre): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'responsable_commercial' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $ligneOffre->filiale_id,
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $ligneOffre->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }
}
