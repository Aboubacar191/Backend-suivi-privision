<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\GrilleScoring;

/**
 * API-L5 components.schemas.VersionResume — projection d'une VERSION de
 * bareme ou de grille TELLE QUE REFERENCEE par un fait (entree, evaluation).
 * Jamais « la version active » : peut parfaitement pointer une version
 * 'archive', cas NORMAL pour un fait ancien (RG-P04, EF-P4.3, ADR-L5-03).
 *
 * @mixin BaremeEntree|GrilleScoring
 */
class VersionResumeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'version' => $this->version,
            'statut' => $this->statut,
            'date_effet' => $this->date_effet?->toDateString(),
        ];
    }
}
