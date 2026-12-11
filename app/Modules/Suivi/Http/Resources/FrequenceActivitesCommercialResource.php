<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L7 components.schemas.FrequenceActivitesCommercial — GET /suivi/
 * tableaux-de-bord/commercial/frequence-activites (mission BI commercial,
 * 14/10/2026, decision utilisateur explicite). $resource ATTENDU : le
 * tableau construit par Modules\Suivi\Services\TableauDeBord::
 * frequenceActivites(), deja a la forme exacte du contrat — MEME PATRON que
 * TableauBordCommercialSuiviResource/ClassementCommerciauxResource
 * (pass-through sans transformation, CLAUDE.md § « toute sortie passe par
 * une Resource » : aucune entite Eloquent brute n'y transite, cette classe
 * est le SEUL point de sortie HTTP).
 */
class FrequenceActivitesCommercialResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'commercial' => $this->resource['commercial'],
            'periode' => $this->resource['periode'],
            'jours' => $this->resource['jours'],
            'total_periode' => $this->resource['total_periode'],
            'par_type_periode' => $this->resource['par_type_periode'],
        ];
    }
}
