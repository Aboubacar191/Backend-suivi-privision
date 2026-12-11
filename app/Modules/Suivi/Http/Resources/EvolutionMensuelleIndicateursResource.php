<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L7 components.schemas.EvolutionMensuelleIndicateurs (EF-12.4 ADDENDUM,
 * Ecart 1 « Devis emis et acceptes par mois », mission BACKEND-suivi du
 * 12/10/2026). $resource ATTENDU : le tableau construit par Modules\Suivi\
 * Services\TableauDeBord::evolutionMensuelleIndicateurs(), deja a la forme
 * exacte du contrat.
 */
class EvolutionMensuelleIndicateursResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'jour_de_reference' => $this->resource['jour_de_reference'],
            'filiales_retenues' => $this->resource['filiales_retenues'],
            'mois' => $this->resource['mois'],
        ];
    }
}
