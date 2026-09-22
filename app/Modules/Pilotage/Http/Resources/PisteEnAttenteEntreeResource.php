<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L5 components.schemas.PisteEnAttenteEntree (docs/api.md ligne 117,
 * x-ambiguites-moa AMB-L5-01). $resource ATTENDU (construit par
 * Modules\Pilotage\Http\Controllers\PisteEnAttenteEntreeController, ENSEMBLE
 * DERIVE, jamais une table) : array{piste: Piste, date_qualification: ?string,
 * anciennete_jours: ?int, lignes_offre_proposees: Collection<LigneOffre>,
 * montant_estime_devis: ?int}.
 *
 * Modules\Pilotage\Http\Resources\PisteResumeResource (DUPLIQUEE de celle
 * de Modules\Suivi, RGL0-04) porte cette projection.
 */
class PisteEnAttenteEntreeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'piste' => new PisteResumeResource($this->resource['piste']),
            'date_qualification' => $this->resource['date_qualification'],
            'anciennete_jours' => $this->resource['anciennete_jours'],
            'lignes_offre_proposees' => LigneOffreResumeResource::collection($this->resource['lignes_offre_proposees']),
            'montant_estime_devis' => $this->resource['montant_estime_devis'],
        ];
    }
}
