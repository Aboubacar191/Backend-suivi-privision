<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L7 components.schemas.EvolutionMensuelle (EF-P8.5). $resource ATTENDU :
 * le tableau construit par Modules\Pilotage\Services\TableauDeBord::
 * evolutionMensuelle(), deja a la forme exacte du contrat.
 */
class EvolutionMensuelleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'filiale' => $this->resource['filiale'],
            'jeu' => $this->resource['jeu'],
            'jour_de_reference' => $this->resource['jour_de_reference'],
            'mois' => $this->resource['mois'],
        ];
    }
}
