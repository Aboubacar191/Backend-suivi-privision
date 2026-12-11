<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L7 components.schemas.TableauBordCommercialPilotage (EF-P8.1).
 * $resource ATTENDU : le tableau construit par Modules\Pilotage\Services\
 * TableauDeBord::commercial(), deja a la forme exacte du contrat.
 */
class TableauBordCommercialPilotageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'commercial' => $this->resource['commercial'],
            'filiale' => $this->resource['filiale'],
            'jeu' => $this->resource['jeu'],
            'jour_de_reference' => $this->resource['jour_de_reference'],
            'part_objectif' => $this->resource['part_objectif'],
            'objectif_ca' => $this->resource['objectif_ca'],
            'ca_signe' => $this->resource['ca_signe'],
            'ecart_absolu' => $this->resource['ecart_absolu'],
            'pipeline' => $this->resource['pipeline'],
            'scores_perimes' => $this->resource['scores_perimes'],
            'rythme_requis' => $this->resource['rythme_requis'],
            'realise_mois_courant' => $this->resource['realise_mois_courant'],
            'par_ligne_offre' => $this->resource['par_ligne_offre'],
        ];
    }
}
