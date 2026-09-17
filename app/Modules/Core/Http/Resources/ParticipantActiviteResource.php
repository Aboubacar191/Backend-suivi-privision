<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\ParticipantActivite;

/**
 * API-L2 components.schemas.ParticipantActivite.
 *
 * @mixin ParticipantActivite
 */
class ParticipantActiviteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'contact' => $this->whenLoaded(
                'contact',
                fn () => $this->contact === null ? null : new ContactResumeResource($this->contact),
            ),
            'utilisateur' => $this->whenLoaded(
                'utilisateur',
                fn () => $this->utilisateur === null ? null : new UtilisateurResumeResource($this->utilisateur),
            ),
        ];
    }
}
