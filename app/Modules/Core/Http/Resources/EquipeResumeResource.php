<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\Equipe;

/**
 * API-L1 components.schemas.EquipeResumee — liste blanche : id, libelle.
 *
 * @mixin Equipe
 */
class EquipeResumeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'libelle' => $this->libelle,
        ];
    }
}
