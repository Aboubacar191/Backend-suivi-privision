<?php

namespace Modules\Pilotage\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Pilotage\Models\BaremeEntree;

/**
 * ARCHI-L5 § ADR-L5-07 — squelette IMPOSE, sans amenagement. Famille
 * PARAMETRAGE (une version de bareme appartient a la filiale, pas a un
 * porteur). Meme predicat que LigneOffrePolicy : commercial L SEULEMENT,
 * admin_groupe tiret.
 *
 * activer() gouverne POST /pilotage/baremes/{id}/activer (ADR-L5-03) : meme
 * perimetre d'ecriture qu'update(), methode dediee parce que la transition
 * de statut est un acte distinct de la modification du contenu.
 *
 * AUCUNE methode delete/supprimer : une version se remplace par une AUTRE
 * version (ADR-L5-03), jamais une suppression physique.
 */
class BaremeEntreePolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    public function view(Utilisateur $utilisateur, BaremeEntree $bareme): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $bareme->filiale_id,
            'responsable_commercial' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $bareme->filiale_id,
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $bareme->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($bareme->filiale_id),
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

    public function update(Utilisateur $utilisateur, BaremeEntree $bareme): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'responsable_commercial' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $bareme->filiale_id,
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $bareme->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * ADR-L5-03 — activation d'une version brouillon. Meme perimetre que
     * update() : l'activation est un acte de l'encadrement, pas du
     * commercial (matrice CDC Pilocom § 9, commercial L seulement).
     */
    public function activer(Utilisateur $utilisateur, BaremeEntree $bareme): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'responsable_commercial' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $bareme->filiale_id,
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $bareme->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }
}
