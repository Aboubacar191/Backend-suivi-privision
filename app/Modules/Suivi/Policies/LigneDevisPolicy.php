<?php

namespace Modules\Suivi\Policies;

use Modules\Core\Models\Devis;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * ARCHI-L4 § ADR-L4-08 — « une ligne n'a pas de droit propre, elle herite
 * de son devis » (API-L4, GET/PUT /suivi/devis/{id}/lignes) : les DEUX
 * methodes operent sur le DEVIS PARENT (Modules\Core\Models\Devis), jamais
 * sur une instance de suivi_ligne_devis. Enregistree sur LigneDevis::class
 * dans SuiviServiceProvider ; l'appel se fait par
 * `authorize('viewAny'|'update', [LigneDevis::class, $devis])`
 * (Illuminate\Auth\Access\Gate::callPolicyMethod retire le marqueur de
 * classe et transmet $devis comme unique argument).
 *
 * Squelette IMPOSE, sans amenagement. update() N'A AUCUNE branche
 * 'dirigeant_groupe' (RG-06, methode d'ECRITURE) : son absence refuse par
 * `default => false`, ce qui preserve la monotonie.
 */
class LigneDevisPolicy
{
    public function viewAny(Utilisateur $utilisateur, Devis $devis): bool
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
}
