<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\Equipe;

/**
 * API-L1 components.schemas.Equipe — liste blanche. `responsable` doit etre
 * eager-charge par l'appelant (with('responsable')) : ce n'est pas a la
 * Resource d'interroger la base (CLAUDE.md § 4).
 *
 * @mixin Equipe
 */
class EquipeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'filiale_id' => $this->filiale_id,
            'libelle' => $this->libelle,
            'responsable' => $this->whenLoaded(
                'responsable',
                fn () => $this->responsable === null ? null : new UtilisateurResumeResource($this->responsable),
            ),
            'actif' => $this->actif,
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}
