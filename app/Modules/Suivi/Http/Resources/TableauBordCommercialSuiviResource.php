<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L7 components.schemas.TableauBordCommercialSuivi (EF-12.1). $resource
 * ATTENDU : le tableau construit par Modules\Suivi\Services\TableauDeBord::
 * commercial(), deja a la forme exacte du contrat.
 */
class TableauBordCommercialSuiviResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'commercial' => $this->resource['commercial'],
            'filiale' => $this->resource['filiale'],
            'periode' => $this->resource['periode'],
            'pistes_par_statut' => $this->resource['pistes_par_statut'],
            'pistes_total' => $this->resource['pistes_total'],
            'actions' => $this->resource['actions'],
            'activites_de_la_semaine' => $this->resource['activites_de_la_semaine'],
            'montant_devis_en_cours' => $this->resource['montant_devis_en_cours'],
            'comptes_non_travailles' => $this->resource['comptes_non_travailles'],
            'mes_pistes_recentes' => $this->resource['mes_pistes_recentes'],
        ];
    }
}
