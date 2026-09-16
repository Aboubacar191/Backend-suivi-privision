<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\Utilisateur;

/**
 * API-L1 components.schemas.UtilisateurResume — liste blanche : id, nom,
 * prenom uniquement. Jamais de mot de passe, jamais de courriel (CA-13).
 *
 * @mixin Utilisateur
 */
class UtilisateurResumeResource extends JsonResource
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
        ];
    }
}
