<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\TiersResumeResource;
use Modules\Core\Models\Piste;

/**
 * Mission BACKEND-L3c2 — API-L3 components.schemas.PisteResume. Projection
 * courte d'une piste (Modules\Core\Models\Piste), utilisee UNIQUEMENT pour
 * rattacher une action (Action.piste) sans rendre la fiche complete de core
 * (CLAUDE.md § 4, liste blanche). Vit dans Suivi\Http\Resources et non dans
 * Core, car ce schema n'est publie que par API-L3 : un module ne reference
 * que Core et lui-meme (CLAUDE.md), jamais l'inverse.
 *
 * La relation tiers est TOUJOURS chargee par le controleur (loadMissing)
 * avant construction : cette Resource ne requete jamais la base.
 *
 * @mixin Piste
 */
class PisteResumeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'intitule' => $this->intitule,
            'statut' => $this->statut,
            'tiers' => new TiersResumeResource($this->tiers),
        ];
    }
}
