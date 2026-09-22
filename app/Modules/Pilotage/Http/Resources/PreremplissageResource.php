<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L5 components.schemas.Preremplissage (EF-P4.7, RG-P06, ADR-L5-06).
 * $resource RENDU TEL QUEL par Pilotage\Services\PreremplissageCritere::
 * pourCritere() (deja livre, jamais reecrit) : array{source: string,
 * couverture: ?string, valeur_proposee: ?int}. Cette Resource ne recalcule
 * RIEN — liste blanche stricte (CLAUDE.md § 4).
 *
 * INVARIANT OPPOSABLE, NON RECALCULE ICI MAIS DEJA TENU PAR LE SERVICE :
 * source = 'indisponible' SI ET SEULEMENT SI couverture est null.
 */
class PreremplissageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'source' => $this->resource['source'],
            'couverture' => $this->resource['couverture'],
            'valeur_proposee' => $this->resource['valeur_proposee'],
        ];
    }
}
