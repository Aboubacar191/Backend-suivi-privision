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
            // Demande directe du 2026-10-09 (hors maquette), API-L2 FonctionDecisionnelleResume :
            // projection INLINE (pas ReferentielResumeResource) pour porter `code` sans le faire
            // fuiter vers les quatre autres referentiels qui partagent cette meme Resource generique
            // (meme raisonnement que Modules\Suivi\Http\Resources\LigneSpectreResource).
            'fonction_decisionnelle' => $this->whenLoaded(
                'fonctionDecisionnelle',
                fn () => $this->fonctionDecisionnelle === null ? null : [
                    'id' => $this->fonctionDecisionnelle->id,
                    'libelle' => $this->fonctionDecisionnelle->libelle,
                    'code' => $this->fonctionDecisionnelle->code,
                ],
            ),
            'actif' => $this->actif,
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}
