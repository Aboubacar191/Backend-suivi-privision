<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L1 components.schemas.ReponseConnexion — CA-11, CA-13. Le jeton en
 * clair n'est jamais stocke cote serveur (Laravel\Sanctum\NewAccessToken::plainTextToken
 * n'est disponible qu'a l'emission).
 *
 * $resource attendu : ['jeton' => string, 'expire_at' => Carbon,
 * 'profil' => array (forme ServiceProfil::pour())].
 */
class ReponseConnexionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'jeton' => $this->resource['jeton'],
            'type' => 'Bearer',
            'expire_at' => $this->resource['expire_at']->toJSON(),
            'utilisateur' => (new ProfilUtilisateurResource($this->resource['profil']))->toArray($request),
        ];
    }
}
