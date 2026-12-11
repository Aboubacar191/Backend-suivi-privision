<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\ReferentielResumeResource;
use Modules\Suivi\Models\SolutionExistante;

/**
 * API-L3 tag Environnement — components.schemas.LigneEnvironnement. Liste
 * BLANCHE stricte (CLAUDE.md § 4) : SEULS id, categorie_solution (resume),
 * detail, date_acquisition et fournisseur sortent — jamais filiale_id,
 * tiers_id, created_by ni updated_by.
 *
 * categorieSolution TOUJOURS chargee par le controleur (with()) avant
 * construction : aucune requete ici.
 *
 * @mixin SolutionExistante
 */
class SolutionExistanteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'categorie_solution' => new ReferentielResumeResource($this->categorieSolution),
            'detail' => $this->detail,
            'date_acquisition' => $this->date_acquisition?->toDateString(),
            'fournisseur' => $this->fournisseur,
        ];
    }
}
