<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\Piste;

/**
 * API-L2 components.schemas.Piste — AUCUN champ de suivi ni de pilotage
 * (CLAUDE.md § 1). tiers, motif, origine_contact et porteur doivent etre
 * eager-charges par l'appelant.
 *
 * @mixin Piste
 */
class PisteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'filiale_id' => $this->filiale_id,
            'tiers_id' => $this->tiers_id,
            'tiers' => $this->whenLoaded('tiers', fn () => new TiersResumeResource($this->tiers)),
            'intitule' => $this->intitule,
            'besoin' => $this->besoin,
            'budget_alloue' => $this->budget_alloue,
            'contraintes' => $this->contraintes,
            'date_decision_estimee' => $this->date_decision_estimee?->toDateString(),
            'premier_contact_nom' => $this->premier_contact_nom,
            'premier_contact_fonction' => $this->premier_contact_fonction,
            'premier_contact_pouvoir' => $this->premier_contact_pouvoir,
            'date_premier_contact' => $this->date_premier_contact?->toDateString(),
            'statut' => $this->statut,
            'concurrence' => $this->concurrence,
            'origine_contact' => $this->whenLoaded(
                'origineContact',
                fn () => $this->origineContact === null ? null : new ReferentielResumeResource($this->origineContact),
            ),
            'motif' => $this->whenLoaded(
                'motif',
                fn () => $this->motif === null ? null : new ReferentielResumeResource($this->motif),
            ),
            'porteur' => $this->whenLoaded(
                'porteur',
                fn () => $this->porteur === null ? null : new UtilisateurResumeResource($this->porteur),
            ),
            'archive' => $this->archive,
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}
