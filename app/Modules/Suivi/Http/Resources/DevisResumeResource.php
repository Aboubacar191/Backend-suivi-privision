<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\UtilisateurResumeResource;
use Modules\Core\Models\Devis;

/**
 * API-L4 components.schemas.DevisResume — projection de l'en-tete
 * core.devis RENDUE PAR LE MODULE suivi (GET/PUT /suivi/devis/{id}/lignes,
 * POST /suivi/devis/{id}/version). Ne remplace PAS Modules\Core\Http\
 * Resources\DevisResource (reference des chemins de core, mission separee,
 * HORS PERIMETRE de cette tranche) : porte ce dont le parcours L4b a besoin
 * et rien de plus.
 *
 * pdf_url / pdf_url_expire_at — ET-09, ADR-L4-07. La generation et la
 * livraison du PDF sont HORS PERIMETRE de cette tranche (L4d) : AUCUN
 * pdf_path n'est genere pour l'instant, donc pdf_url et pdf_url_expire_at
 * sont TOUJOURS null ici, ce qui EST la valeur correcte tant qu'aucun PDF
 * n'existe (meme regle qu'API-L4 : « null quand aucun PDF n'a ete
 * genere »). pdf_path lui-meme N'EST LU NULLE PART dans cette classe
 * (occurrences_de_pdf_path_dans_une_sortie = 0, ADR-L4-07).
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
            'pdf_url' => null,
            'pdf_url_expire_at' => null,
            'created_by' => $this->createur === null ? null : new UtilisateurResumeResource($this->createur),
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}
