<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;

/**
 * API-L1 POST /referentiels/{ressource}, schema EcritureElementReferentiel
 * — ADR-L1-06, EF-2.1 a EF-2.5. Commune aux quatre referentiels sans champ
 * propre (origine_contact, fonction_decisionnelle, categorie_solution,
 * motif_perte) ; TypeActivite etend cette classe
 * (Modules\Core\Http\Requests\EcritureTypeActiviteRequest) pour ajouter
 * compte_rdv.
 *
 * libelle borne a 120 (BUG-L1-05, QA-L1 iteration 1) : les cinq tables de
 * referentiel ont ete elargies de varchar(100) a varchar(120) par
 * database/migrations/core/2026_09_16_000031_elargir_longueurs_conformes_a_api_l1.php
 * pour rejoindre le maxLength du contrat OpenAPI gele.
 */
class EcritureElementReferentielRequest extends FormRequest
{
    use ValideExistenceDeTable;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'libelle' => ['required', 'string', 'min:1', 'max:120'],
            'ordre' => ['sometimes', 'integer', 'min:0', 'max:32767'],
            'filiale_id' => ['sometimes', 'integer', 'min:1', $this->regleExiste('core.filiale')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'libelle.required' => 'Le libelle est obligatoire.',
            'filiale_id.exists' => "Cette filiale n'existe pas.",
        ];
    }
}
