<?php

namespace Modules\Suivi\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Suivi\Models\QualificationTiers;

/**
 * Decision LLM Council D3 (16/11/2026) — suivi_qualification_tiers.
 * Suit le meme regime que SolutionExistantePolicy et SpectrePolicy sur le
 * tiers (AccessibleParTiersCommercial : detention du compte OU piste active
 * chez ce tiers).
 */
class QualificationTiersPolicy
{
    public function view(Utilisateur $utilisateur, QualificationTiers $qualification): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $qualification->accessibleParCommercial($utilisateur),
            'responsable_commercial' => $qualification->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $qualification->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($qualification->filiale_id),
            'admin_groupe' => false,
            default => false,
        });
    }

    public function update(Utilisateur $utilisateur, QualificationTiers $qualification): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $qualification->accessibleParCommercial($utilisateur),
            'responsable_commercial' => $qualification->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $qualification->filiale_id,
            'dirigeant_groupe' => false,
            'admin_groupe' => false,
            default => false,
        });
    }
}
