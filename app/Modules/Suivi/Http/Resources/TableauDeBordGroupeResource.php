<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L7 components.schemas.TableauBordGroupeSuivi (EF-12.3). $resource
 * ATTENDU : le tableau construit par Modules\Suivi\Services\TableauDeBord::
 * groupe(), deja a la forme exacte du contrat — cette classe est le SEUL
 * point de sortie HTTP (CLAUDE.md § 2 : toute sortie passe par une
 * Resource), aucune entite Eloquent brute n'y transite.
 */
class TableauDeBordGroupeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'devise_consolidation' => $this->resource['devise_consolidation'],
            'periode' => $this->resource['periode'],
            'filiales_retenues' => $this->resource['filiales_retenues'],
            'totaux' => $this->resource['totaux'],
            'par_filiale' => $this->resource['par_filiale'],
        ];
    }
}
