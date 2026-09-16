<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use Modules\Core\Http\Resources\Concerns\FormateDate;
use Modules\Core\Models\PerimetreSupervision;

/**
 * API-L1 components.schemas.Perimetre — EF-1.4, RG-06.
 *
 * $resource attendu : ['utilisateur_id' => int, 'lignes' =>
 * Collection<PerimetreSupervision>] avec les relations filiale et
 * attribuePar EAGER-CHARGEES par l'appelant (Modules\Core\Services\GestionPerimetre::lister()
 * puis ->load(['filiale', 'attribuePar'])) : cette Resource ne requete
 * jamais la base (CLAUDE.md § 4).
 */
class PerimetreResource extends JsonResource
{
    use FormateDate;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Collection<int, PerimetreSupervision> $lignes */
        $lignes = $this->resource['lignes'];

        $filiales = [];

        foreach ($lignes as $ligne) {
            $filiales[] = array_merge(
                (new FilialeResumeResource($ligne->filiale))->toArray($request),
                [
                    'attribue_at' => $this->dateVersJson($ligne->attribue_at),
                    'attribue_par' => $ligne->attribuePar === null ? null : (new UtilisateurResumeResource($ligne->attribuePar))->toArray($request),
                ],
            );
        }

        return [
            'utilisateur_id' => $this->resource['utilisateur_id'],
            'filiales' => $filiales,
        ];
    }
}
