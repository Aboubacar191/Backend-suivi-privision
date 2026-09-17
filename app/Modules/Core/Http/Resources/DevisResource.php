<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;
use Modules\Core\Models\Devis;

/**
 * API-L2 components.schemas.Devis — EN-TETE SEUL. Aucun champ de
 * suivi.ligne_devis, aucune lecture de ce schema (ADR-L2-05, EF-P1.6).
 *
 * Amendement MOA du 17/09/2026 (EF-11.15, ET-09) — bon_accord_url et
 * bon_accord_url_expire_at REMPLACENT toute exposition de
 * core.devis.bon_accord_path : cette propriete n'est LUE NULLE PART dans
 * ce tableau, uniquement testee (!== null) pour decider s'il faut generer
 * l'URL. C'est ce qui garantit qu'un chemin de systeme de fichiers ne peut
 * pas fuiter par ce DTO, meme apres une migration future qui ajouterait un
 * champ dessus par erreur : la liste blanche ci-dessous ne le nomme pas.
 *
 * L'URL est RECALCULEE a CHAQUE serialisation (jamais stockee), signee pour
 * 900 secondes (15 minutes, valeur fixee par le contrat), et pointe vers la
 * route nommee 'devis.bon-accord' (routes/api.php), SEUL point de livraison
 * (middleware 'signed', hors de x-livraison-bon-accord.paths a dessein).
 * GENEREE ICI SEULEMENT PARCE QUE CETTE RESOURCE N'EST INSTANCIEE, DANS
 * DevisController, QU'APRES $this->authorize(...) : la Policy est donc deja
 * verifiee au moment de la generation, sous Global Scope — l'URL ne cree
 * aucun acces qui n'existait pas.
 *
 * @mixin Devis
 */
class DevisResource extends JsonResource
{
    private const DUREE_VALIDITE_SECONDES = 900;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $expireAt = $this->bon_accord_path !== null
            ? now()->addSeconds(self::DUREE_VALIDITE_SECONDES)
            : null;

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
            'bon_accord_url' => $this->bon_accord_path !== null
                ? URL::temporarySignedRoute('devis.bon-accord', $expireAt, ['id' => $this->id])
                : null,
            'bon_accord_url_expire_at' => $expireAt?->toJSON(),
            'contact_destinataire' => $this->whenLoaded(
                'contactDestinataire',
                fn () => $this->contactDestinataire === null ? null : new ContactResumeResource($this->contactDestinataire),
            ),
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}
