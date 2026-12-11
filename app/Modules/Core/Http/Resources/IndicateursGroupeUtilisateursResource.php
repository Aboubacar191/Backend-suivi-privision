<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L1 components.schemas.IndicateursGroupeUtilisateurs — GET
 * /utilisateurs/indicateurs-groupe. Mission dev-backend (ecran admin_groupe
 * /utilisateurs, 15/10/2026, docs/decisions.md). $resource ATTENDU : le
 * tableau deja a la forme exacte du contrat, rendu par
 * Modules\Core\Services\IndicateursAdministration::bandeauUtilisateurs() —
 * MEME PATRON QUE IndicateursGroupeFilialesResource.
 *
 * $resource : array{deux_facteurs: array{valeur: string|null, numerateur: int, denominateur: int}, commerciaux_sans_deux_facteurs: int, comptes_verrouilles: int}
 */
class IndicateursGroupeUtilisateursResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'deux_facteurs' => $this->resource['deux_facteurs'],
            'commerciaux_sans_deux_facteurs' => $this->resource['commerciaux_sans_deux_facteurs'],
            'comptes_verrouilles' => $this->resource['comptes_verrouilles'],
        ];
    }
}
