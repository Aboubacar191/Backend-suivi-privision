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
 * historique_statut cache UNIQUEMENT la demande de conversion EN ATTENTE
 * (nouveau_statut = 'client' ET valide_par NULL, meme filtre que
 * Modules\Core\Models\HistoriqueStatutTiers::scopeValides()) : une demande
 * en attente n'a pas a s'afficher comme une conversion faite (CA-36).
 * conversion_en_attente lit la meme collection chargee, sans requete
 * supplementaire.
 *
 * RG-26 (ajout) — la bascule automatique Ancien client
 * (Core\Services\TransitionStatutTiers::basculerAncienClient()) ecrit elle
 * aussi valide_par NULL (aucun acteur humain), mais sur nouveau_statut =
 * 'ancien_client' : ce n'est PAS une demande en attente, elle DOIT rester
 * visible. D'ou le filtre scope a 'client' ci-dessous, plutot qu'un blanket
 * whereNotNull('valide_par') qui l'aurait cachee a tort.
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
                    $this->historiqueStatuts
                        ->reject(fn (HistoriqueStatutTiers $ligne): bool => $ligne->nouveau_statut === 'client' && $ligne->valide_par === null)
                        ->values()
                ),
            ),
            // nb_contacts_actifs est un ALIAS de loadCount(), absent du
            // docblock @property (gele) de Modules\Core\Models\Tiers : meme
            // contournement que Modules\Core\Http\Resources\ElementReferentielResource.
            'nb_contacts_actifs' => $this->resource->getAttribute('nb_contacts_actifs'),
        ];
    }
}
