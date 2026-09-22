<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L5 components.schemas.ResultatEvaluation (EF-P4.4, EF-P4.9, RG-P06,
 * RG-P08, RG-P20). $resource ATTENDU (construit par le controleur) :
 * array{evaluation: Evaluation, score: int, probabilite_avant: ?string,
 * probabilite_apres: ?string, ca_pondere: ?int, valeur_piste: ?int,
 * source_valeur: ?string, diagnostic: list<array>}. LES DEUX PROBABILITES
 * SONT DES CHAINES A QUATRE DECIMALES OU null, JAMAIS UN NOMBRE JSON
 * (ADR-L5-01) — deja produites par Pilotage\Services\CalculProbabilite.
 */
class ResultatEvaluationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'evaluation' => new EvaluationResource($this->resource['evaluation']),
            'score' => $this->resource['score'],
            'probabilite_avant' => $this->resource['probabilite_avant'],
            'probabilite_apres' => $this->resource['probabilite_apres'],
            'ca_pondere' => $this->resource['ca_pondere'],
            'valeur_piste' => $this->resource['valeur_piste'],
            'source_valeur' => $this->resource['source_valeur'],
            'diagnostic' => LigneDiagnosticResource::collection($this->resource['diagnostic']),
        ];
    }
}
