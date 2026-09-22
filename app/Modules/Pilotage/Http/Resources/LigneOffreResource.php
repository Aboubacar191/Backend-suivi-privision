<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\ReferentielResumeResource;
use Modules\Pilotage\Models\LigneOffre;

/**
 * API-L5 components.schemas.LigneOffre (EF-P2.1, EF-P2.4, RG-P02). Liste
 * BLANCHE stricte (CLAUDE.md § 4). La relation categoriesSolution est
 * TOUJOURS chargee par le controleur (loadMissing) avant construction :
 * cette Resource n'emet aucune requete.
 *
 * @mixin LigneOffre
 */
class LigneOffreResource extends JsonResource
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
            'actif' => $this->actif,
            'categories_solution' => ReferentielResumeResource::collection(
                $this->categoriesSolution->map(fn ($pivot) => $pivot->categorieSolution)->filter()->values()
            ),
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}
