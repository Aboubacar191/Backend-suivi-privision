<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L2 components.schemas.ResultatConversion — POST /tiers/{id}/convertir
 * et POST /tiers/{id}/conversion/valider. Le tableau source est construit
 * par le controleur a partir du Tiers rafraichi et de la ligne
 * Modules\Core\Models\HistoriqueStatutTiers rendue par
 * Modules\Core\Services\ConversionTiers (service livre, non reecrit).
 * $resource est le tableau ['tiers' => Tiers, 'conversion_en_attente' =>
 * bool, 'demande' => HistoriqueStatutTiers|null] assemble par le
 * controleur, jamais une entite brute rendue telle quelle.
 */
class ResultatConversionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'tiers' => new TiersResource($this->resource['tiers']),
            'conversion_en_attente' => $this->resource['conversion_en_attente'],
            'demande' => $this->resource['demande'] === null ? null : new LigneHistoriqueStatutTiersResource($this->resource['demande']),
        ];
    }
}
