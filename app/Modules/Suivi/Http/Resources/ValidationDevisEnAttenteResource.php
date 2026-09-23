<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Suivi\Models\ValidationDevis;

/**
 * API-L4 components.schemas.ValidationDevisEnAttente — UN ELEMENT de la file
 * du valideur (ARB-L4-07, GET /suivi/validations-devis) : la COMPOSITION de
 * deux DTO deja publies par ce contrat, ValidationDevis et DevisResume.
 * AUCUN CHAMP NOUVEAU n'est invente.
 *
 * Les CINQ INVARIANTS (API-L4) sont garantis en AMONT par
 * Modules\Suivi\Services\CircuitValidationDevis::fileAttente() (decision
 * 'en_attente', niveau decidable, auteur exclu, ordre des niveaux) et par
 * Modules\Suivi\Http\Resources\DevisResumeResource (pdf_url et
 * pdf_url_expire_at toujours null tant qu'aucun PDF n'existe, statut et
 * numero refletes tels quels) : cette classe ne fait que composer, elle ne
 * verifie rien de plus.
 *
 * $validation->devis DOIT etre pre-charge (setRelation) par le controleur,
 * en LOT pour toute la page (Modules\Suivi\Http\Controllers\
 * ValidationDevisController::index) — jamais un par element : la Policy et
 * cette Resource derivent toutes deux leur droit/affichage du devis, et
 * sans chargement par lot chaque element couterait sa propre requete.
 */
class ValidationDevisEnAttenteResource extends JsonResource
{
    /**
     * @param  array{total_ht: int, total_tva: int, total_ttc: int, total_recurrent_mensuel_ht: int, remise_globale: string, ventilation_tva: list<array{taux_tva: string, base_ht: int, montant_tva: int}>}  $totauxDuDevis
     */
    public function __construct(ValidationDevis $ligneValidation, private readonly array $totauxDuDevis)
    {
        parent::__construct($ligneValidation);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'validation' => new ValidationDevisResource($this->resource),
            'devis' => new DevisResumeResource($this->resource->devis, $this->totauxDuDevis),
        ];
    }
}
