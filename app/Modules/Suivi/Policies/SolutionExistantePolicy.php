<?php

namespace Modules\Suivi\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Suivi\Models\SolutionExistante;

/**
 * ARCHI-L3 § ADR-L3-06 — « SolutionExistantePolicy suit le regime de
 * SpectrePolicy sur le tiers » : meme predicat (detention du compte OU piste
 * active chez ce tiers), porte par Modules\Suivi\Models\Concerns\
 * AccessibleParTiersCommercial. Squelette IMPOSE, sans amenagement.
 *
 * AMB-L3-02 : view() est appelee par Modules\Suivi\Http\Controllers\
 * SolutionExistanteController::index (GET /suivi/tiers/{id}/environnement,
 * API-L3 tag Environnement) ; create() est desormais AUSSI appelee par
 * SolutionExistanteController::store (POST, mission dev-backend du
 * 07/10/2026) — en DOUBLE GARDE avec view() sur une instance non persistee
 * (voir le docblock du controleur pour l'arbitrage retenu face a
 * ContactPolicy::create). viewAny() et update() restent ecrites par
 * anticipation : aucune route ne les appelle encore, mission ulterieure
 * separee.
 */
class SolutionExistantePolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    public function view(Utilisateur $utilisateur, SolutionExistante $solution): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $solution->accessibleParCommercial($utilisateur),
            'responsable_commercial' => $solution->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $solution->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($solution->filiale_id),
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

    public function update(Utilisateur $utilisateur, SolutionExistante $solution): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $solution->accessibleParCommercial($utilisateur),
            'responsable_commercial' => $solution->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $solution->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }
}
