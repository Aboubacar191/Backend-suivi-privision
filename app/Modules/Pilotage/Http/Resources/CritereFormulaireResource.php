<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Pilotage\Models\CritereScoring;

/**
 * API-L5 components.schemas.CritereFormulaire (EF-P4.4). $resource ATTENDU
 * (construit par le controleur) : array{critere: CritereScoring,
 * preremplissage: ?array{source: string, couverture: ?string,
 * valeur_proposee: ?int}}. 'preremplissage' est deja CALCULE par le
 * controleur via Pilotage\Services\PreremplissageCritere (PULL, ADR-L5-06) :
 * null ICI signifie « aucune source declaree, ou 'porteur_interne' (non
 * implemente en L5) » — a NE PAS confondre avec source = 'indisponible'
 * (rien n'etait cense etre propose, contre quelque chose qui devait l'etre
 * et n'a pas pu l'etre).
 */
class CritereFormulaireResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var CritereScoring $critere */
        $critere = $this->resource['critere'];
        $preremplissage = $this->resource['preremplissage'];

        return [
            'id' => $critere->id,
            'libelle' => $critere->libelle,
            'description' => $critere->description,
            'ordre' => $critere->ordre,
            'options' => OptionCritereResource::collection($critere->options),
            'preremplissage' => $preremplissage === null ? null : new PreremplissageResource($preremplissage),
        ];
    }
}
