<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L7 components.schemas.IndicateursCommerciaux (EF-12.4, Should).
 * $resource ATTENDU : le tableau construit par Modules\Suivi\Services\
 * TableauDeBord::indicateurs(), deja a la forme exacte du contrat.
 */
class IndicateursCommerciauxResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'periode' => $this->resource['periode'],
            'filiales_retenues' => $this->resource['filiales_retenues'],
            'taux_conversion_prospect_client' => $this->resource['taux_conversion_prospect_client'],
            'taux_transformation' => $this->resource['taux_transformation'],
            'delai_moyen_premier_contact_offre_jours' => $this->resource['delai_moyen_premier_contact_offre_jours'],
            'ticket_moyen_devis_accepte' => $this->resource['ticket_moyen_devis_accepte'],
            'remise_moyenne_consentie_montant' => $this->resource['remise_moyenne_consentie_montant'],
            'remise_moyenne_consentie_taux' => $this->resource['remise_moyenne_consentie_taux'],
            'couverture_decisionnelle_moyenne' => $this->resource['couverture_decisionnelle_moyenne'],
        ];
    }
}
