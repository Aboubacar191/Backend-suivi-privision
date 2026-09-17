<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\HistoriqueStatutTiers;

/**
 * API-L2 components.schemas.LigneHistoriqueStatutTiers.
 *
 * @mixin HistoriqueStatutTiers
 */
class LigneHistoriqueStatutTiersResource extends JsonResource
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
            'motif' => $this->motif,
            // Modules\Core\Models\HistoriqueStatutTiers::$date est NON
            // NULLABLE (@property Carbon) : appel direct.
            'date' => $this->date->toJSON(),
            'valide_par' => $this->whenLoaded(
                'valideur',
                fn () => $this->valideur === null ? null : new UtilisateurResumeResource($this->valideur),
            ),
            'piste_id' => $this->piste_id,
            'devis_id' => $this->devis_id,
        ];
    }
}
