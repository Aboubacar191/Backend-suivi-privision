<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Pilotage\Models\DetailEvaluation;

/**
 * API-L5 components.schemas.DetailEvaluation (EF-P4.4). Les relations
 * critere/option sont TOUJOURS chargees par le controleur (with) avant
 * construction : cette Resource n'emet aucune requete.
 *
 * @mixin DetailEvaluation
 */
class DetailEvaluationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'critere_id' => $this->critere_id,
            'critere_libelle' => $this->critere->libelle,
            'option_id' => $this->option_id,
            'option_libelle' => $this->option->libelle,
            'points' => $this->points,
        ];
    }
}
