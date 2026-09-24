<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L7 components.schemas.PrevisionsGroupe (EF-P8.4). $resource ATTENDU :
 * le tableau construit par Modules\Pilotage\Services\TableauDeBord::
 * groupe(), deja a la forme exacte du contrat.
 */
class PrevisionsGroupeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'devise_consolidation' => $this->resource['devise_consolidation'],
            'jour_de_reference' => $this->resource['jour_de_reference'],
            'filiales_retenues' => $this->resource['filiales_retenues'],
            'totaux' => $this->resource['totaux'],
            'par_filiale' => $this->resource['par_filiale'],
        ];
    }
}
