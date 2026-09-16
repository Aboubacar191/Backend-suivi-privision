<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L1 components.schemas.AccuseReception — reponse identique dans tous
 * les cas (standards.identification_negative), qu'un compte corresponde ou
 * non a l'adresse fournie.
 */
class AccuseReceptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'message' => $this->resource['message'],
        ];
    }
}
