<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\Contact;

/**
 * API-L2 components.schemas.ContactResume — projection minimale utilisee
 * dans ParticipantActivite.contact et Devis.contact_destinataire.
 *
 * @mixin Contact
 */
class ContactResumeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nom' => $this->nom,
            'prenom' => $this->prenom,
            'fonction' => $this->fonction,
        ];
    }
}
