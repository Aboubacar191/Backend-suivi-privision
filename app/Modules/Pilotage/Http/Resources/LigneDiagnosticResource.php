<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L5 components.schemas.LigneDiagnostic (x-ambiguites-moa AMB-L5-04) —
 * FORME DERIVEE, aucune regle de gestion inventee : par critere, l'option
 * retenue, ses points, le maximum DANS LA VERSION DE GRILLE UTILISEE, et
 * l'ecart. $resource ATTENDU : array{critere_id: int, critere_libelle:
 * string, option_libelle: ?string, points: int, points_max: int, ecart:
 * int}, construit par Modules\Pilotage\Http\Controllers\
 * EvaluationController a partir du detail deja enregistre (aucun calcul
 * supplementaire ici).
 */
class LigneDiagnosticResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'critere_id' => $this->resource['critere_id'],
            'critere_libelle' => $this->resource['critere_libelle'],
            'option_libelle' => $this->resource['option_libelle'],
            'points' => $this->resource['points'],
            'points_max' => $this->resource['points_max'],
            'ecart' => $this->resource['ecart'],
        ];
    }
}
