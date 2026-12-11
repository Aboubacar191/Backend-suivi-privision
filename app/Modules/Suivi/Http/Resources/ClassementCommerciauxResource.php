<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L7 components.schemas.ClassementCommerciauxSuivi — GET /suivi/
 * tableaux-de-bord/classement-commerciaux (mission BI dirigeant_groupe,
 * 13/10/2026, decision utilisateur explicite). $resource ATTENDU : le
 * tableau construit par Modules\Suivi\Services\TableauDeBord::
 * classementCommerciaux(), deja a la forme exacte du contrat — MEME PATRON
 * que TableauDeBordGroupeResource (pass-through sans transformation,
 * CLAUDE.md § « toute sortie passe par une Resource » : aucune entite
 * Eloquent brute n'y transite, cette classe est le SEUL point de sortie
 * HTTP).
 */
class ClassementCommerciauxResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'periode' => $this->resource['periode'],
            'filiales_retenues' => $this->resource['filiales_retenues'],
            'classement' => $this->resource['classement'],
        ];
    }
}
