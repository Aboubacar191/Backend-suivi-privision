<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Pilotage\Models\OptionCritere;

/**
 * API-L5 components.schemas.OptionCritere (EF-P4.1).
 *
 * @mixin OptionCritere
 */
class OptionCritereResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'libelle' => $this->libelle,
            'points' => $this->points,
            'ordre' => $this->ordre,
        ];
    }
}
