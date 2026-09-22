<?php

namespace Modules\Pilotage\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Pilotage\Models\ProbabiliteHistorique;

/**
 * ARCHI-L5 § ADR-L5-07 — squelette IMPOSE, sans amenagement. Famille OBJETS
 * DE PISTE, LECTURE SEULE POUR TOUS : les lignes naissent de
 * Pilotage\Services\HistoriqueProbabilite (appele par les Listeners),
 * JAMAIS d'une requete HTTP. AUCUNE methode create, update NI delete.
 */
class ProbabiliteHistoriquePolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    public function view(Utilisateur $utilisateur, ProbabiliteHistorique $historique): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $historique->piste->estIntervenantActif($utilisateur),
            'responsable_commercial' => $historique->piste->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $historique->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($historique->filiale_id),
            'admin_groupe' => false,
            default => false,
        });
    }
}
