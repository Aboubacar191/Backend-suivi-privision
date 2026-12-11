<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Suivi\Models\QualificationTiers;

/**
 * Decision LLM Council D3 (16/11/2026) — representation JSON de la
 * qualification financiere et actionnariale d'un tiers.
 *
 * @mixin QualificationTiers
 */
class QualificationTiersResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'tiers_id' => $this->tiers_id,
            'filiale_id' => $this->filiale_id,
            'groupe_appartenance' => $this->groupe_appartenance,
            'forme_juridique' => $this->forme_juridique,
            'capital_social' => $this->capital_social,
            'part_actionnariat_prive' => $this->part_actionnariat_prive !== null
                ? (string) $this->part_actionnariat_prive
                : null,
            'part_actionnariat_public' => $this->part_actionnariat_public !== null
                ? (string) $this->part_actionnariat_public
                : null,
            'nombre_filiales' => $this->nombre_filiales,
            'nombre_agences' => $this->nombre_agences,
            'date_creation_entreprise' => $this->date_creation_entreprise?->toDateString(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}
