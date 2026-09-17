<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\Devis;

/**
 * API-L2 components.schemas.Devis — EN-TETE SEUL. Aucun champ de
 * suivi.ligne_devis, aucune lecture de ce schema (ADR-L2-05, EF-P1.6).
 *
 * @mixin Devis
 */
class DevisResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'filiale_id' => $this->filiale_id,
            'piste_id' => $this->piste_id,
            'numero' => $this->numero,
            'version' => $this->version,
            'parent_id' => $this->parent_id,
            'date_emission' => $this->date_emission?->toDateString(),
            'date_validite' => $this->date_validite?->toDateString(),
            'date_acceptation' => $this->date_acceptation?->toDateString(),
            'total_ht' => $this->total_ht,
            'total_tva' => $this->total_tva,
            'total_ttc' => $this->total_ttc,
            'total_recurrent_mensuel_ht' => $this->total_recurrent_mensuel_ht,
            'duree_engagement_mois' => $this->duree_engagement_mois,
            'devise' => $this->devise,
            'remise_globale' => (string) $this->remise_globale,
            'statut' => $this->statut,
            'mode_remise' => $this->mode_remise,
            'externe' => $this->externe,
            'pdf_path' => $this->pdf_path,
            'contact_destinataire' => $this->whenLoaded(
                'contactDestinataire',
                fn () => $this->contactDestinataire === null ? null : new ContactResumeResource($this->contactDestinataire),
            ),
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}
