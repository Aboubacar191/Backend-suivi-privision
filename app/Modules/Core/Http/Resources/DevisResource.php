<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;
use Modules\Core\Models\Devis;

/**
 * API-L2 components.schemas.Devis — EN-TETE SEUL. Aucun champ de
 * suivi_ligne_devis, aucune lecture de ce schema (ADR-L2-05, EF-P1.6).
 *
 * Amendement MOA du 17/09/2026 (EF-11.15, ET-09) — bon_accord_url et
 * bon_accord_url_expire_at REMPLACENT toute exposition de
 * core_devis.bon_accord_path : cette propriete n'est LUE NULLE PART dans
 * ce tableau, uniquement testee (!== null) pour decider s'il faut generer
 * l'URL. C'est ce qui garantit qu'un chemin de systeme de fichiers ne peut
 * pas fuiter par ce DTO, meme apres une migration future qui ajouterait un
 * champ dessus par erreur : la liste blanche ci-dessous ne le nomme pas.
 *
 * ARB-L4-01 EXECUTE (fermeture de fuite, ET-09/ADR-L4-07, seuil
 * occurrences_de_pdf_path_dans_une_sortie = 0) — MEME REGLE, MEME PATRON,
 * APPLIQUEE A pdf_url / pdf_url_expire_at : core_devis.pdf_path N'EST LU
 * NULLE PART dans ce tableau, uniquement teste (!== null) pour decider s'il
 * faut generer l'URL. Point de livraison : route nommee 'devis.pdf'
 * (routes/api.php), decrite en x-livraison-pdf (API-L4.json, rappelee au
 * meme caractere pres par API-L2.json), hors du groupe 'module:suivi' a
 * dessein — la generation du PDF est une capacite de suivi, sa livraison
 * une capacite de core.
 *
 * Les URL sont RECALCULEES a CHAQUE serialisation (jamais stockees), signees
 * pour 900 secondes (15 minutes, valeur fixee par le contrat), et pointent
 * vers leurs routes nommees respectives ('devis.bon-accord', 'devis.pdf'),
 * SEULS points de livraison (middleware 'signed', hors des `paths` de leurs
 * contrats a dessein). GENEREES ICI SEULEMENT PARCE QUE CETTE RESOURCE N'EST
 * INSTANCIEE, DANS DevisController, QU'APRES $this->authorize(...) : la
 * Policy est donc deja verifiee au moment de la generation, sous Global
 * Scope — l'URL ne cree aucun acces qui n'existait pas.
 *
 * AJOUT DU 08/10/2026 (ecran Devis, liste globale, ecran 80) — piste
 * (PisteResume) et commercial (UtilisateurResume|null) PROJETENT la piste
 * DEJA rattachee par piste_id : AUCUNE colonne nouvelle, AUCUN calcul.
 * ANTI-N+1 : DevisController eager-charge piste.tiers et piste.porteur par
 * un with() GROUPE sur la page entiere, jamais une requete par ligne — ces
 * deux champs lisent donc des relations DEJA en memoire, sans requete
 * supplementaire a la serialisation. AUCUNE FUITE DE PERIMETRE : la piste
 * projetee est celle, et uniquement celle, deja rattachee a CE devis sous
 * le MEME Global Scope de filiale (RIEN de suivi, RIEN de pilotage,
 * CLAUDE.md regle 1).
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
        $bonAccordExpireAt = $this->bon_accord_path !== null
            ? now()->addSeconds(self::DUREE_VALIDITE_SECONDES)
            : null;

        $pdfExpireAt = $this->pdf_path !== null
            ? now()->addSeconds(self::DUREE_VALIDITE_SECONDES)
            : null;

        return [
            'id' => $this->id,
            'filiale_id' => $this->filiale_id,
            'piste_id' => $this->piste_id,
            'piste' => $this->whenLoaded('piste', fn () => new PisteResumeResource($this->piste)),
            'commercial' => $this->whenLoaded(
                'piste',
                fn () => $this->piste->relationLoaded('porteur') && $this->piste->porteur !== null
                    ? new UtilisateurResumeResource($this->piste->porteur)
                    : null,
            ),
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
            'pdf_url' => $this->pdf_path !== null
                ? URL::temporarySignedRoute('devis.pdf', $pdfExpireAt, ['id' => $this->id])
                : null,
            'pdf_url_expire_at' => $pdfExpireAt?->toJSON(),
            'bon_accord_url' => $this->bon_accord_path !== null
                ? URL::temporarySignedRoute('devis.bon-accord', $bonAccordExpireAt, ['id' => $this->id])
                : null,
            'bon_accord_url_expire_at' => $bonAccordExpireAt?->toJSON(),
            'contact_destinataire' => $this->whenLoaded(
                'contactDestinataire',
                fn () => $this->contactDestinataire === null ? null : new ContactResumeResource($this->contactDestinataire),
            ),
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}
