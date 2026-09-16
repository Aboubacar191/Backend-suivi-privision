<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\Resultats\VerificationDesactivation;

/**
 * API-L1 components.schemas.ResultatDesactivation — CA-20, ADR-L1-07.
 *
 * $resource attendu : ['utilisateur' => Utilisateur, 'resultat' =>
 * VerificationDesactivation].
 */
class ResultatDesactivationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Utilisateur $utilisateur */
        $utilisateur = $this->resource['utilisateur'];
        /** @var VerificationDesactivation $resultat */
        $resultat = $this->resource['resultat'];

        return [
            'utilisateur' => (new UtilisateurResource($utilisateur))->toArray($request),
            'etat_verification' => $resultat->etat->value,
            'verifications' => $resultat->verifications,
            'avertissements' => $resultat->avertissements,
        ];
    }
}
