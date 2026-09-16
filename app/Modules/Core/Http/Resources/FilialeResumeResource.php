<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\Filiale;

/**
 * API-L1 components.schemas.FilialeResumee — liste blanche : id, code,
 * raison_sociale uniquement.
 *
 * @mixin Filiale
 */
class FilialeResumeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'raison_sociale' => $this->raison_sociale,
        ];
    }
}
