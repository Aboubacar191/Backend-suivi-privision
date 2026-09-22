<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L5 components.schemas.TotauxPipeline (EF-P5.4). $resource ATTENDU :
 * array{pipeline_brut: int, pipeline_pondere: int, nb_pistes: int,
 * couverture: null}. 'couverture' vaut TOUJOURS null en L5 (AMB-L5-08) :
 * l'objectif de periode qui la rendrait calculable appartient au lot L6.
 */
class TotauxPipelineResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'pipeline_brut' => $this->resource['pipeline_brut'],
            'pipeline_pondere' => $this->resource['pipeline_pondere'],
            'nb_pistes' => $this->resource['nb_pistes'],
            'couverture' => null,
        ];
    }
}
