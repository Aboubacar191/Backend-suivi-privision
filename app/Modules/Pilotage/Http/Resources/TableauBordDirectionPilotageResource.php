<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L7 components.schemas.TableauBordDirectionPilotage (EF-P8.3).
 * $resource ATTENDU : le tableau construit par Modules\Pilotage\Services\
 * TableauDeBord::direction(), deja a la forme exacte du contrat.
 */
class TableauBordDirectionPilotageResource extends JsonResource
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
            'objectif_ca' => $this->resource['objectif_ca'],
            'ca_signe' => $this->resource['ca_signe'],
            'ecart_absolu' => $this->resource['ecart_absolu'],
            'ecart_relatif' => $this->resource['ecart_relatif'],
            'couverture_pipeline' => $this->resource['couverture_pipeline'],
            'statut_courant' => $this->resource['statut_courant'],
            'par_ligne_offre' => $this->resource['par_ligne_offre'],
        ];
    }
}
