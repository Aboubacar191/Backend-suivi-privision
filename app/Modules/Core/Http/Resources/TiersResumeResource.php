<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\Tiers;

/**
 * API-L2 components.schemas.TiersResume — projection courte, utilisee dans
 * les listes de doublons et les rattachements (Piste.tiers notamment).
 *
 * @mixin Tiers
 */
class TiersResumeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'raison_sociale' => $this->raison_sociale,
            'code_client' => $this->code_client,
            'rccm' => $this->rccm,
            'statut' => $this->statut,
        ];
    }
}
