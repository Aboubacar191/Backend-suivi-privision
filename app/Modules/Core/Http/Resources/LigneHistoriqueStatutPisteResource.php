<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\HistoriqueStatutPiste;

/**
 * API-L2 components.schemas.LigneHistoriqueStatutPiste.
 *
 * @mixin HistoriqueStatutPiste
 */
class LigneHistoriqueStatutPisteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ancien_statut' => $this->ancien_statut,
            'nouveau_statut' => $this->nouveau_statut,
            'motif' => $this->whenLoaded(
                'motif',
                fn () => $this->motif === null ? null : new ReferentielResumeResource($this->motif),
            ),
            'commentaire' => $this->commentaire,
            // Modules\Core\Models\HistoriqueStatutPiste::$date est NON
            // NULLABLE (@property Carbon, useCurrent()) : appel direct.
            'date' => $this->date->toJSON(),
            'auteur' => $this->whenLoaded(
                'auteur',
                fn () => $this->auteur === null ? null : new UtilisateurResumeResource($this->auteur),
            ),
        ];
    }
}
