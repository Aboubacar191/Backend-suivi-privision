<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L7 components.schemas.IndicateursCommerciaux (EF-12.4, Should).
 * $resource ATTENDU : le tableau construit par Modules\Suivi\Services\
 * TableauDeBord::indicateurs(), deja a la forme exacte du contrat.
 *
 * ADDENDUM (mission BACKEND-suivi, Ecart 2 « Par commercial », 12/10/2026) :
 * 'par_commercial' EST ADDITIF ET OPTIONNEL — PRESENT UNIQUEMENT QUAND le
 * service a resolu une equipe (voir TableauDeBord::indicateurs()), ABSENT DU
 * TABLEAU PHP SINON. isset() ET NON array_key_exists() : la cle est soit
 * absente, soit une liste (jamais null), donc les deux tests coincident ici,
 * mais isset() est l'idiome du reste de ce fichier et des Resources voisines.
 */
class IndicateursCommerciauxResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $donnees = [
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

        if (isset($this->resource['par_commercial'])) {
            $donnees['par_commercial'] = $this->resource['par_commercial'];
        }

        return $donnees;
    }
}
