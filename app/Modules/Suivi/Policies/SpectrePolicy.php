<?php

namespace Modules\Suivi\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Suivi\Contracts\SpectreAccessible;

/**
 * ARCHI-L3 § ADR-L3-06 — GOUVERNE DEUX MODELES : suivi_spectre_decision
 * (porte par un TIERS) et suivi_spectre_piste (porte par une PISTE), via
 * l'interface Modules\Suivi\Contracts\SpectreAccessible. « Le droit sur un
 * spectre derive de la piste (ou du tiers) qui le porte » : lire cette
 * Policy ne suffit pas, il faut connaitre celui du parent — documente ici,
 * a l'endroit exact ou cette indirection s'applique.
 *
 * Squelette IMPOSE, sans amenagement (ADR-L3-06). AUCUNE branche
 * 'dirigeant_groupe' sur update() (RG-06, RG-P01, methode d'ECRITURE).
 */
class SpectrePolicy
{
    public function view(Utilisateur $utilisateur, SpectreAccessible $spectre): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $spectre->accessibleParCommercial($utilisateur),
            'responsable_commercial' => $spectre->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $spectre->filialeId(),
            'dirigeant_groupe' => $utilisateur->superviseFiliale($spectre->filialeId()),
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * PUT (remplacement du spectre) — meme perimetre que view(), sans le
     * volet lecture-seule de dirigeant_groupe.
     */
    public function update(Utilisateur $utilisateur, SpectreAccessible $spectre): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $spectre->accessibleParCommercial($utilisateur),
            'responsable_commercial' => $spectre->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $spectre->filialeId(),
            'admin_groupe' => false,
            default => false,
        });
    }
}
