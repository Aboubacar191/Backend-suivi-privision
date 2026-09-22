<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L5 components.schemas.GrilleActivePourSaisie (EF-P4.4, EF-P4.7).
 * $resource ATTENDU : array{grille: GrilleScoring, criteres:
 * list<array{critere: CritereScoring, preremplissage: ?array}>} — ENSEMBLE
 * COMPLET, JAMAIS PAGINE (paginer une grille rendrait la somme des maxima
 * invisible). Construit par le controleur ; null quand la filiale n'a
 * active aucune grille (le controleur ne construit alors pas cette
 * Resource).
 */
class GrilleActivePourSaisieResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $grille = $this->resource['grille'];

        return [
            'id' => $grille->id,
            'version' => $grille->version,
            'date_effet' => $grille->date_effet?->toDateString(),
            'score_min' => $grille->score_min,
            'criteres' => CritereFormulaireResource::collection($this->resource['criteres']),
        ];
    }
}
