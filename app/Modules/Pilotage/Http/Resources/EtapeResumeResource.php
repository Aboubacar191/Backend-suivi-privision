<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Pilotage\Models\EtapeBareme;

/**
 * API-L5 components.schemas.EtapeResume — projection de l'etape de bareme
 * choisie a l'entree au pipeline.
 *
 * @mixin EtapeBareme
 */
class EtapeResumeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'rang' => $this->rang,
            'libelle' => $this->libelle,
        ];
    }
}
