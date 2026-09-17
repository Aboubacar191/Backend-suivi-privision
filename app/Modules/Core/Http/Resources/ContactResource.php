<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\Contact;

/**
 * API-L2 components.schemas.Contact.
 *
 * @mixin Contact
 */
class ContactResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'filiale_id' => $this->filiale_id,
            'tiers_id' => $this->tiers_id,
            'nom' => $this->nom,
            'prenom' => $this->prenom,
            'fonction' => $this->fonction,
            'telephone' => $this->telephone,
            'email' => $this->email,
            'fonction_decisionnelle' => $this->whenLoaded(
                'fonctionDecisionnelle',
                fn () => $this->fonctionDecisionnelle === null ? null : new ReferentielResumeResource($this->fonctionDecisionnelle),
            ),
            'actif' => $this->actif,
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}
