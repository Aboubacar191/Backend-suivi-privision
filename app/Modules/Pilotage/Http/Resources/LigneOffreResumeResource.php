<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Pilotage\Models\LigneOffre;

/**
 * API-L5 components.schemas.LigneOffreResume — projection minimale pour
 * rattacher une entree ou une ligne de pipeline sans rendre le referentiel
 * entier. 'actif' est rendu pour que le client signale une ligne d'offre
 * desactivee encore portee par une entree existante (EF-P2.4) : une entree
 * n'est pas invalidee par la desactivation de sa ligne d'offre.
 *
 * @mixin LigneOffre
 */
class LigneOffreResumeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'libelle' => $this->libelle,
            'actif' => $this->actif,
        ];
    }
}
