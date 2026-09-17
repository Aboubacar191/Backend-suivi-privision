<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\UtilisateurResumeResource;

/**
 * Mission BACKEND-L3c1 — API-L3 components.schemas.LigneChargePortefeuille
 * (ARB-L3-03). $resource est un TABLEAU (pas un modele Eloquent) :
 * ['commercial' => Utilisateur, 'equipe_id' => ?int, 'comptes_actifs' => int,
 * 'montant_potentiel_total' => int, 'comptes_non_travailles' => int,
 * 'actions_en_retard' => int], assemble par
 * Modules\Suivi\Http\Controllers\ChargePortefeuilleController a partir de
 * Modules\Suivi\Services\ChargePortefeuille::pourCommerciaux() — meme patron
 * d'acces ($this->resource['cle']) que Modules\Core\Http\Resources\
 * PerimetreResource.
 *
 * Quatre indicateurs, AUCUN CINQUIEME (CLAUDE.md § 1, pas d'emprunt a
 * pilotage) : une ligne entierement a zero est LEGITIME et n'est jamais
 * filtree (un commercial sans portefeuille est l'information cherchee).
 */
class LigneChargePortefeuilleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'commercial' => new UtilisateurResumeResource($this->resource['commercial']),
            'equipe_id' => $this->resource['equipe_id'],
            'comptes_actifs' => $this->resource['comptes_actifs'],
            'montant_potentiel_total' => $this->resource['montant_potentiel_total'],
            'comptes_non_travailles' => $this->resource['comptes_non_travailles'],
            'actions_en_retard' => $this->resource['actions_en_retard'],
        ];
    }
}
