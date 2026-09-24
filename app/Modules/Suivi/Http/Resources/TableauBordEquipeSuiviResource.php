<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L7 components.schemas.TableauBordEquipeSuivi (EF-12.2). $resource
 * ATTENDU : le tableau construit par Modules\Suivi\Services\TableauDeBord::
 * equipe(), deja a la forme exacte du contrat.
 */
class TableauBordEquipeSuiviResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'equipe' => $this->resource['equipe'],
            'filiale' => $this->resource['filiale'],
            'periode' => $this->resource['periode'],
            'activites_par_commercial' => $this->resource['activites_par_commercial'],
            'activites_total' => $this->resource['activites_total'],
            'devis_emis' => $this->resource['devis_emis'],
            'pistes_dormantes' => $this->resource['pistes_dormantes'],
        ];
    }
}
