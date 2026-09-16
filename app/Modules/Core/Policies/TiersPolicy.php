<?php

namespace Modules\Core\Policies;

use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * ARCHI-L2 § ADR-L2-02 — PREMIERE Policy commerciale du projet. SQUELETTE
 * IMPOSE : chaque methode publique est UNE SEULE INSTRUCTION (un `return
 * RolesCumules::unAuMoins(...)`), aucun flot de controle (`if`, `else`,
 * `foreach`, `?:`, `??`) — GARDE 1. Chaque branche de role est un OCTROI
 * CONDITIONNEL, jamais un refus au nom d'un autre role porte : c'est ce qui
 * rend BUG-L1-14 impossible (docs/dette-bugs.md), verifie par la GARDE 2
 * (monotonie de l'octroi, tests/Unit/Architecture).
 *
 * dirigeant_groupe est LECTURE SEULE sur le contenu commercial (RG-06,
 * RG-P01) : aucune branche 'dirigeant_groupe' sur une methode d'ECRITURE, son
 * absence refuse par `default => false`, ce qui est monotone.
 *
 * AUCUNE methode delete/supprimer (RG-22, ADR-L2-06).
 */
class TiersPolicy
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
    public function view(Utilisateur $utilisateur, Tiers $tiers): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $tiers->titulaire_id === $utilisateur->id,
            'responsable_commercial' => $tiers->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $tiers->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($tiers->filiale_id),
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

    public function update(Utilisateur $utilisateur, Tiers $tiers): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $tiers->titulaire_id === $utilisateur->id,
            'responsable_commercial' => $tiers->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $tiers->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * RG-22, ADR-L2-06 — sortie par statut = 'archive', jamais de
     * suppression physique.
     */
    public function archiver(Utilisateur $utilisateur, Tiers $tiers): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $tiers->titulaire_id === $utilisateur->id,
            'responsable_commercial' => $tiers->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $tiers->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * RG-25, US-21/US-25, ADR-L2-04 — DEMANDER la conversion (Core\Services\
     * ConversionTiers::demander()). Meme perimetre d'ecriture que update().
     */
    public function convertir(Utilisateur $utilisateur, Tiers $tiers): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $tiers->titulaire_id === $utilisateur->id,
            'responsable_commercial' => $tiers->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $tiers->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * US-25, ADR-L2-04 — VALIDER une conversion en attente (Core\Services\
     * ConversionTiers::valider()) : reserve a l'encadrement de l'equipe, pas
     * au commercial demandeur lui-meme (meme principe de segregation que le
     * valideur de devis, docs/securite-droits.md).
     */
    public function validerConversion(Utilisateur $utilisateur, Tiers $tiers): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'responsable_commercial' => $tiers->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $tiers->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }
}
