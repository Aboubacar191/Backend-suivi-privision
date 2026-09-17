<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\HistoriqueStatutTiers;
use Modules\Core\Models\Tiers;

/**
 * API-L2 components.schemas.TiersDetaille (allOf Tiers). GET /tiers/{id} —
 * l'appelant doit avoir eager-charge 'historiqueStatuts.valideur' (ordre
 * date desc) et le compte 'contacts as nb_contacts_actifs' (actif=true) :
 * cette Resource ne fait AUCUNE requete (CLAUDE.md § 4).
 *
 * historique_statut ne rend QUE les lignes VALIDEES (valide_par NOT NULL,
 * meme filtre que Modules\Core\Models\HistoriqueStatutTiers::scopeValides()) :
 * une demande en attente n'a pas a s'afficher comme une conversion faite
 * (CA-36). conversion_en_attente lit la meme collection chargee, sans
 * requete supplementaire.
 *
 * @mixin Tiers
 */
class TiersDetailleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...(new TiersResource($this->resource))->toArray($request),
            'conversion_en_attente' => $this->whenLoaded(
                'historiqueStatuts',
                fn () => $this->historiqueStatuts->contains(
                    fn (HistoriqueStatutTiers $ligne): bool => $ligne->nouveau_statut === 'client' && $ligne->valide_par === null
                ),
            ),
            'historique_statut' => $this->whenLoaded(
                'historiqueStatuts',
                fn () => LigneHistoriqueStatutTiersResource::collection(
                    $this->historiqueStatuts->whereNotNull('valide_par')->values()
                ),
            ),
            // nb_contacts_actifs est un ALIAS de loadCount(), absent du
            // docblock @property (gele) de Modules\Core\Models\Tiers : meme
            // contournement que Modules\Core\Http\Resources\ElementReferentielResource.
            'nb_contacts_actifs' => $this->resource->getAttribute('nb_contacts_actifs'),
        ];
    }
}
