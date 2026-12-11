<?php

namespace Modules\Suivi\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * Decision LLM Council D2 (16/11/2026) — GET /suivi/planning/semaine.
 * Meme regime exact que TableauDeBordPolicy::voirCommercial() : un commercial
 * consulte son propre agenda ; un responsable_commercial celui d'un membre de
 * son equipe ; un dg_filiale celui d'un commercial de sa filiale ; un
 * dirigeant_groupe celui d'une filiale supervisee.
 */
class PlanningPolicy
{
    public function voirSemaine(Utilisateur $utilisateur, ?Utilisateur $sujet): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $sujet !== null && $sujet->id === $utilisateur->id,
            'responsable_commercial' => $sujet !== null && $utilisateur->equipe_id !== null && $sujet->equipe_id === $utilisateur->equipe_id,
            'dg_filiale' => $sujet !== null && $utilisateur->filiale_id !== null && $sujet->filiale_id === $utilisateur->filiale_id,
            'dirigeant_groupe' => $sujet !== null && $sujet->filiale_id !== null && $utilisateur->superviseFiliale($sujet->filiale_id),
            'admin_groupe' => false,
            default => false,
        });
    }
}
