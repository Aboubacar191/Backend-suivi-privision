<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\TiersResumeResource;
use Modules\Core\Http\Resources\UtilisateurResumeResource;
use Modules\Suivi\Models\AffectationCompte;

/**
 * Mission BACKEND-L3c1 — API-L3 components.schemas.Affectation. Liste
 * BLANCHE stricte (CLAUDE.md § 4) : seuls les champs du contrat sortent.
 *
 * filiale_id est CELLE DU TIERS, ecrite par Modules\Suivi\Services\
 * AffectationCompte, jamais celle de l'utilisateur authentifie — rendue ici
 * pour tracabilite, jamais acceptee en entree (EcritureAffectationLotRequest,
 * ReaffectationAffectationRequest : 'filiale_id' => 'prohibited').
 *
 * Les relations tiers/commercial/affecte_par sont TOUJOURS chargees par le
 * controleur (loadMissing) avant construction de cette Resource : elle ne
 * requete jamais la base (CLAUDE.md § 4).
 *
 * @mixin AffectationCompte
 */
class AffectationResource extends JsonResource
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
            'commercial' => new UtilisateurResumeResource($this->commercial),
            'affecte_par' => $this->affectePar === null ? null : new UtilisateurResumeResource($this->affectePar),
            'objectif' => $this->objectif,
            'montant_potentiel' => $this->montant_potentiel,
            'echeance' => $this->echeance->toDateString(),
            'priorite' => $this->priorite,
            'consignes' => $this->consignes,
            'statut' => $this->statut,
            'motif_cloture' => $this->motif_cloture,
            'cloture_at' => $this->cloture_at?->toJSON(),
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}
