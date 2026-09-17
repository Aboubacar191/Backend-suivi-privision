<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\TiersResumeResource;
use Modules\Core\Http\Resources\UtilisateurResumeResource;
use Modules\Suivi\Models\DemandeAttribution;

/**
 * Mission BACKEND-L3c1 — API-L3 components.schemas.DemandeAttribution.
 * Liste BLANCHE stricte (CLAUDE.md § 4). decideur est NUL tant que statut
 * vaut 'en_attente' (CHECK chk_demande_attribution_decision, ARB-L3-06) : ce
 * DTO se contente de refleter l'etat, il n'invente rien.
 *
 * Relations tiers/demandeur/decideur TOUJOURS chargees par le controleur
 * (loadMissing) avant construction : aucune requete ici.
 *
 * @mixin DemandeAttribution
 */
class DemandeAttributionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'filiale_id' => $this->filiale_id,
            'tiers' => new TiersResumeResource($this->tiers),
            'demandeur' => new UtilisateurResumeResource($this->demandeur),
            'type' => $this->type,
            'role_demande' => $this->role_demande,
            'justification' => $this->justification,
            'statut' => $this->statut,
            'motif_decision' => $this->motif_decision,
            'decideur' => $this->decideur === null ? null : new UtilisateurResumeResource($this->decideur),
            'decide_at' => $this->decide_at?->toJSON(),
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}
