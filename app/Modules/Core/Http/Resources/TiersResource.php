<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\Tiers;

/**
 * API-L2 components.schemas.Tiers — liste blanche stricte : aucun champ hors
 * de ce schema, aucune entite brute (CLAUDE.md § 4). titulaire doit etre
 * eager-charge par l'appelant (with('titulaire')) : ce n'est pas a la
 * Resource d'interroger la base.
 *
 * @mixin Tiers
 */
class TiersResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'filiale_id' => $this->filiale_id,
            'code_client' => $this->code_client,
            'raison_sociale' => $this->raison_sociale,
            'groupe_appartenance' => $this->groupe_appartenance,
            'forme_juridique' => $this->forme_juridique,
            'capital' => $this->capital,
            'activite' => $this->activite,
            'rccm' => $this->rccm,
            'compte_contribuable' => $this->compte_contribuable,
            'adresse_geo' => $this->adresse_geo,
            'adresse_postale' => $this->adresse_postale,
            'ville' => $this->ville,
            'email' => $this->email,
            'site_web' => $this->site_web,
            'telephone' => $this->telephone,
            'fax' => $this->fax,
            'nb_filiales' => $this->nb_filiales,
            'nb_agences' => $this->nb_agences,
            'date_creation' => $this->date_creation?->toDateString(),
            'effectif' => $this->effectif,
            'chiffre_affaires' => $this->chiffre_affaires,
            'actionnariat' => $this->actionnariat,
            'statut' => $this->statut,
            'converti_at' => $this->converti_at?->toDateString(),
            'complete_pct' => $this->complete_pct,
            'adresse_facturation' => $this->adresse_facturation,
            'conditions_paiement' => $this->conditions_paiement,
            'titulaire' => $this->whenLoaded(
                'titulaire',
                fn () => $this->titulaire === null ? null : new UtilisateurResumeResource($this->titulaire),
            ),
            'contact_facturation_id' => $this->contact_facturation_id,
            'piste_origine_id' => $this->piste_origine_id,
            'devis_origine_id' => $this->devis_origine_id,
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}
