<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;
use Modules\Core\Http\Resources\UtilisateurResumeResource;
use Modules\Core\Models\Devis;

/**
 * API-L4 components.schemas.DevisResume — projection de l'en-tete
 * core.devis RENDUE PAR LE MODULE suivi (GET/PUT /suivi/devis/{id}/lignes,
 * POST /suivi/devis/{id}/version). Ne remplace PAS Modules\Core\Http\
 * Resources\DevisResource (reference des chemins de core, mission separee) :
 * porte ce dont le parcours L4b a besoin et rien de plus.
 *
 * pdf_url / pdf_url_expire_at — ET-09, ADR-L4-07, ARB-L4-01 EXECUTE
 * (L4d-1). MEME PATRON EXACT QUE Modules\Core\Http\Resources\DevisResource
 * et bon_accord_url : l'URL est DERIVEE, jamais stockee, RECALCULEE a
 * chaque serialisation, signee 900 secondes, et pointe vers la route
 * nommee 'devis.pdf' (routes/api.php, x-livraison-pdf). pdf_path lui-meme
 * N'EST LU NULLE PART ailleurs qu'en comparaison (!== null) dans cette
 * classe (occurrences_de_pdf_path_dans_une_sortie = 0, ADR-L4-07).
 *
 * LA CONDITION pdf_path !== null DOIT PRECEDER TOUT CALCUL DE SIGNATURE
 * (mission L4d-1) : sur GET /suivi/validations-devis, pdf_path vaut
 * TOUJOURS null — un devis en validation n'a pas de numero (RG-32) et
 * POST /suivi/devis/{id}/pdf refuse un devis non numerote. Calculer une
 * signature pour chaque ligne de cette page serait 25 signatures
 * calculees pour 25 valeurs nulles ; la garde ci-dessous l'evite en
 * construction, pas par optimisation ulterieure.
 *
 * AUCUN pdf_path n'est genere avant L4d-2 (generation du PDF, HORS
 * PERIMETRE de cette tranche) : pdf_url et pdf_url_expire_at valent donc
 * TOUJOURS null aujourd'hui, ce qui EST la valeur correcte tant qu'aucun
 * PDF n'existe — la derivation est correcte des sa premiere ecriture, sans
 * qu'il faille y revenir.
 *
 * 'modifiable' est un CHAMP DERIVE ET NON STOCKE (RG-33) : true si et
 * seulement si statut vaut 'brouillon' ou 'en_validation'. Publie pour
 * l'affichage client, jamais comme protection reelle (CLAUDE.md § 3) — le
 * refus reel est porte par le service ET par un trigger PostgreSQL.
 *
 * La relation `createur` DOIT etre chargee par le controleur avant
 * construction : aucune requete ici.
 *
 * @mixin Devis
 */
class DevisResumeResource extends JsonResource
{
    private const DUREE_VALIDITE_SECONDES = 900;

    /**
     * @param  array{total_ht: int, total_tva: int, total_ttc: int, total_recurrent_mensuel_ht: int, remise_globale: string, ventilation_tva: list<array{taux_tva: string, base_ht: int, montant_tva: int}>}  $totaux
     */
    public function __construct(Devis $devis, private readonly array $totaux)
    {
        parent::__construct($devis);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $pdfExpireAt = $this->pdf_path !== null
            ? now()->addSeconds(self::DUREE_VALIDITE_SECONDES)
            : null;

        return [
            'id' => $this->id,
            'filiale_id' => $this->filiale_id,
            'numero' => $this->numero,
            'version' => $this->version,
            'parent_id' => $this->parent_id,
            'statut' => $this->statut,
            'modifiable' => in_array($this->statut, ['brouillon', 'en_validation'], true),
            'remise_globale' => (string) $this->remise_globale,
            'duree_engagement_mois' => $this->duree_engagement_mois,
            'date_emission' => $this->date_emission?->toDateString(),
            'totaux' => new TotauxDevisResource($this->totaux),
            'pdf_url' => $this->pdf_path !== null
                ? URL::temporarySignedRoute('devis.pdf', $pdfExpireAt, ['id' => $this->id])
                : null,
            'pdf_url_expire_at' => $pdfExpireAt?->toJSON(),
            'created_by' => $this->createur === null ? null : new UtilisateurResumeResource($this->createur),
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}
