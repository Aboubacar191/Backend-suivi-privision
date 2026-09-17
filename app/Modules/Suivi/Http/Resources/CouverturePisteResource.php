<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Mission BACKEND-L3c2 — API-L3 components.schemas.CouverturePiste, RG-09.
 * $resource attendu : array{couverture: ?string, decideurs_vus: int,
 * poids_total: int}, rendu TEL QUEL par
 * Modules\Suivi\Services\CouvertureDecisionnelle::detailPourPiste() (ARB-L3-04)
 * — cette Resource ne recalcule RIEN, elle ne fait que refuser toute fuite
 * de champ supplementaire (liste blanche, CLAUDE.md § 4).
 *
 * INVARIANT OPPOSABLE (verifie par un test dedie, jamais ici) : couverture
 * est null SI ET SEULEMENT SI poids_total vaut 0. couverture est deja une
 * CHAINE a 4 decimales ou null (jamais un flottant) — produite par le
 * service, cette Resource ne fait aucune conversion numerique qui pourrait
 * la corrompre.
 */
class CouverturePisteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'couverture' => $this->resource['couverture'],
            'decideurs_vus' => $this->resource['decideurs_vus'],
            'poids_total' => $this->resource['poids_total'],
        ];
    }
}
