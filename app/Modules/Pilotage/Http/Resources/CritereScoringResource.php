<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Pilotage\Models\CritereScoring;

/**
 * API-L5 components.schemas.CritereScoring (EF-P4.1, EF-P4.7) — un critere
 * TEL QUE PORTE PAR UNE VERSION (Bareme.criteres), sans preremplissage : la
 * proposition n'a de sens qu'au moment de la SAISIE d'une evaluation (voir
 * CritereFormulaireResource, sur la grille ACTIVE uniquement).
 *
 * @mixin CritereScoring
 */
class CritereScoringResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'libelle' => $this->libelle,
            'description' => $this->description,
            'ordre' => $this->ordre,
            'source_preremplissage' => $this->source_preremplissage,
            'options' => OptionCritereResource::collection($this->whenLoaded('options')),
        ];
    }
}
