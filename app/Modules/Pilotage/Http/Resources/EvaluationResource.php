<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\UtilisateurResumeResource;
use Modules\Pilotage\Models\Evaluation;

/**
 * API-L5 components.schemas.Evaluation (EF-P4.3, EF-P4.4, RG-P20). 'grille'
 * pointe LA VERSION UTILISEE, jamais « la grille active » (EF-P4.3).
 * activite_declenchante NULL = « spontanee », jamais « inconnue » (EF-P4.5).
 * Relations TOUJOURS chargees par le controleur.
 *
 * @mixin Evaluation
 */
class EvaluationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'date' => $this->date->toJSON(),
            'score' => $this->score,
            'grille' => new VersionResumeResource($this->grille),
            'score_min_grille' => $this->grille->score_min,
            'commentaire' => $this->commentaire,
            'auteur' => new UtilisateurResumeResource($this->auteur),
            // EF-P4.5 — null = SPONTANEE, jamais « inconnue ». Projection
            // minimale {id, libelle} (schema ReferentielResume) batie a la
            // main : Modules\Core\Models\Activite n'est pas un
            // Modules\Core\Models\Referentiel (son libelle est 'objet'),
            // ReferentielResumeResource ne s'y applique donc pas telle quelle.
            'activite_declenchante' => $this->activiteDeclenchante === null ? null : [
                'id' => $this->activiteDeclenchante->id,
                'libelle' => $this->activiteDeclenchante->objet,
            ],
            'details' => DetailEvaluationResource::collection($this->whenLoaded('details')),
            'created_at' => $this->created_at?->toJSON(),
        ];
    }
}
