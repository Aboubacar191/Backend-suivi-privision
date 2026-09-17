<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Services\Resultats\CandidatDoublonTiers;

/**
 * API-L2 components.schemas.DoublonCandidat — projete depuis le DTO
 * Modules\Core\Services\Resultats\CandidatDoublonTiers rendu par
 * Modules\Core\Services\DetectionDoublonTiers::detecter() (service livre,
 * non reecrit).
 *
 * @mixin CandidatDoublonTiers
 */
class DoublonCandidatResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            // code_client est TOUJOURS NULL ici : Modules\Core\Services\
            // Resultats\CandidatDoublonTiers (DTO du service livre, non
            // reecrit) ne le transporte pas. Limite acceptee : un doublon
            // n'est signale qu'a la CREATION/au RENOMMAGE d'un tiers, avant
            // toute conversion, un code_client reel y est donc rarissime.
            'tiers' => [
                'id' => $this->id,
                'raison_sociale' => $this->raisonSociale,
                'code_client' => null,
                'rccm' => $this->rccm,
                'statut' => $this->statut,
            ],
            'critere' => $this->critere,
        ];
    }
}
