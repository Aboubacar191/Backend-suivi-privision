<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\AffectationPiste;
use Modules\Core\Models\Piste;

/**
 * API-L2 components.schemas.PisteDetaillee (allOf Piste). GET /pistes/{id}
 * — l'appelant doit avoir eager-charge 'affectationsActives.utilisateur',
 * 'categoriesSolution.categorieSolution', 'historiqueStatuts.motif',
 * 'historiqueStatuts.auteur' et les comptes 'devis as nb_devis' /
 * 'activites as nb_activites' : cette Resource ne fait AUCUNE requete
 * (CLAUDE.md § 4). Rien du module suivi, rien du module pilotage.
 *
 * @mixin Piste
 */
class PisteDetailleeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...(new PisteResource($this->resource))->toArray($request),
            'co_commerciaux' => $this->whenLoaded(
                'affectationsActives',
                fn () => UtilisateurResumeResource::collection(
                    $this->affectationsActives
                        ->where('role', 'co_commercial')
                        ->map(fn (AffectationPiste $affectation) => $affectation->utilisateur)
                        ->filter()
                        ->values()
                ),
            ),
            'categories_solution' => $this->whenLoaded(
                'categoriesSolution',
                fn () => ReferentielResumeResource::collection(
                    $this->categoriesSolution->map(fn ($ligne) => $ligne->categorieSolution)->filter()->values()
                ),
            ),
            'historique_statut' => $this->whenLoaded(
                'historiqueStatuts',
                fn () => LigneHistoriqueStatutPisteResource::collection($this->historiqueStatuts),
            ),
            // nb_devis/nb_activites sont des ALIAS de loadCount(), absents
            // du docblock @property (gele) de Modules\Core\Models\Piste :
            // Larastan les traite comme la liste EXHAUSTIVE des proprietes
            // magiques. getAttribute() est une methode REELLEMENT declaree
            // par Illuminate\Database\Eloquent\Model (meme contournement
            // que Modules\Core\Http\Resources\ElementReferentielResource).
            'nb_devis' => $this->resource->getAttribute('nb_devis'),
            'nb_activites' => $this->resource->getAttribute('nb_activites'),
        ];
    }
}
