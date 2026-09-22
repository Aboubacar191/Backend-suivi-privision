<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Pilotage\Models\EtapeBareme;

/**
 * API-L5 components.schemas.EtapeBareme (EF-P3.1, EF-P3.2). Les probabilites
 * sortent TELLES QUELLES : le modele les caste deja en 'string' (ADR-L5-01),
 * jamais un float ni un round().
 *
 * @mixin EtapeBareme
 */
class EtapeBaremeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'rang' => $this->rang,
            'libelle' => $this->libelle,
            'proba_avec_concurrence' => $this->proba_avec_concurrence,
            'proba_sans_concurrence' => $this->proba_sans_concurrence,
        ];
    }
}
