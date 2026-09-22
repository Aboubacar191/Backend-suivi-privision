<?php

namespace Modules\Pilotage\Policies;

use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Pilotage\Models\Evaluation;

/**
 * ARCHI-L5 § ADR-L5-07 — squelette IMPOSE, sans amenagement. Famille OBJETS
 * DE PISTE, meme patron que EntreePipelinePolicy.
 *
 * Matrice CDC Pilocom § 9 : commercial C et L SEULEMENT sur les siennes.
 * dirigeant_groupe = L (perimetre) sur view() seulement.
 *
 * AUCUNE methode update NI delete (RG-P20 : « aucune evaluation n'est
 * supprimable », et aucune modification — une evaluation erronee se
 * corrige par une NOUVELLE evaluation, qui devient la derniere).
 */
class EvaluationPolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    public function view(Utilisateur $utilisateur, Evaluation $evaluation): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $evaluation->piste->estIntervenantActif($utilisateur),
            'responsable_commercial' => $evaluation->piste->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $evaluation->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($evaluation->filiale_id),
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * EF-P4.4 — enregistrement d'une evaluation sur UNE piste donnee
     * (Gate::authorize('create', [Evaluation::class, $piste])).
     */
    public function create(Utilisateur $utilisateur, Piste $piste): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $piste->estIntervenantActif($utilisateur),
            'responsable_commercial' => $piste->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $piste->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }
}
