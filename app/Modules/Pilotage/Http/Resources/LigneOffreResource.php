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
        /** @var LigneOffre $ligne */
        $ligne = $this->resource;

        // Modules\Pilotage\Models\LigneOffre (deja livre, jamais reecrit) ne
        // declare pas de relation 'categoriesSolution' : le controleur
        // l'attache via setRelation() (Modules\Pilotage\Http\Controllers\
        // LigneOffreController::chargerCategories). getRelation() est une
        // methode REELLEMENT declaree par Illuminate\Database\Eloquent\
        // Model, elle contourne la limitation Larastan sur les proprietes
        // magiques sans toucher au modele.
        $categories = [];

        if ($ligne->relationLoaded('categoriesSolution')) {
            foreach ($ligne->getRelation('categoriesSolution') as $pivot) {
                if ($pivot->categorieSolution !== null) {
                    $categories[] = $pivot->categorieSolution;
                }
            }
        }

        return [
            'id' => $ligne->id,
            'libelle' => $ligne->libelle,
            'description' => $ligne->description,
            'ordre' => $ligne->ordre,
            'actif' => $ligne->actif,
            'categories_solution' => ReferentielResumeResource::collection($categories),
            'created_at' => $ligne->created_at?->toJSON(),
            'updated_at' => $ligne->updated_at?->toJSON(),
        ];
    }
}
