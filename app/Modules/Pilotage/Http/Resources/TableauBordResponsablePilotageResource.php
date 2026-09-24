<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L7 components.schemas.TableauBordResponsablePilotage (EF-P8.2).
 * $resource ATTENDU : le tableau construit par Modules\Pilotage\Services\
 * TableauDeBord::responsable(), deja a la forme exacte du contrat.
 */
class TableauBordResponsablePilotageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'equipe' => $this->resource['equipe'],
            'filiale' => $this->resource['filiale'],
            'jeu' => $this->resource['jeu'],
            'jour_de_reference' => $this->resource['jour_de_reference'],
            'totaux' => $this->resource['totaux'],
            'par_commercial' => $this->resource['par_commercial'],
        ];
    }
}
