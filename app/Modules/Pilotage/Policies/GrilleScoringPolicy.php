<?php

namespace Modules\Pilotage\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Pilotage\Models\GrilleScoring;

/**
 * ARCHI-L5 § ADR-L5-07 — squelette IMPOSE, sans amenagement. Famille
 * PARAMETRAGE, meme patron que BaremeEntreePolicy (ADR-L5-03 : meme cycle de
 * vie brouillon -> actif -> archive).
 *
 * AUCUNE methode delete/supprimer : une version se remplace par une AUTRE
 * version, jamais une suppression physique.
 */
class GrilleScoringPolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    public function view(Utilisateur $utilisateur, GrilleScoring $grille): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $grille->filiale_id,
            'responsable_commercial' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $grille->filiale_id,
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $grille->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($grille->filiale_id),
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

    public function update(Utilisateur $utilisateur, GrilleScoring $grille): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'responsable_commercial' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $grille->filiale_id,
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $grille->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * ADR-L5-03, ADR-L5-04 — activation d'une version brouillon (verifie
     * RG-P06 dans Pilotage\Services\ActivationGrille). Meme perimetre que
     * update().
     */
    public function activer(Utilisateur $utilisateur, GrilleScoring $grille): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'responsable_commercial' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $grille->filiale_id,
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $grille->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }
}
