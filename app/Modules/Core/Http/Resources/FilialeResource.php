<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\Filiale;

/**
 * API-L1 components.schemas.Filiale — liste blanche des champs publics.
 *
 * @mixin Filiale
 */
class FilialeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'groupe_id' => $this->groupe_id,
            'code' => $this->code,
            'raison_sociale' => $this->raison_sociale,
            'pays' => $this->pays,
            'devise' => $this->devise,
            'rccm' => $this->rccm,
            'compte_contribuable' => $this->compte_contribuable,
            'adresse' => $this->adresse,
            'telephone' => $this->telephone,
            'email' => $this->email,
            'logo_path' => $this->logo_path,
            'actif' => $this->actif,
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}
