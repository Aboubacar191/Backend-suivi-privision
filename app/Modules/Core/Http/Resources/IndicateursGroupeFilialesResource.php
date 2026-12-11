<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L1 components.schemas.IndicateursGroupeFiliales — GET
 * /filiales/indicateurs-groupe. Mission dev-backend (ecran admin_groupe
 * /filiales-groupe, 15/10/2026, docs/decisions.md). $resource ATTENDU : le
 * tableau deja a la forme exacte du contrat, rendu par
 * Modules\Core\Services\IndicateursAdministration::bandeauGroupe() — MEME
 * PATRON QUE Modules\Suivi\Http\Resources\TableauDeBordGroupeResource,
 * aucune entite Eloquent brute n'y transite.
 *
 * $resource : array{connexions_30_jours: int, echecs_connexion_30_jours: int, comptes_verrouilles: int}
 */
class IndicateursGroupeFilialesResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'connexions_30_jours' => $this->resource['connexions_30_jours'],
            'echecs_connexion_30_jours' => $this->resource['echecs_connexion_30_jours'],
            'comptes_verrouilles' => $this->resource['comptes_verrouilles'],
        ];
    }
}
