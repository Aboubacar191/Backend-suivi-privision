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
 * libelle borne a 100 et non 120 comme l'annonce le schema OpenAPI : les
 * cinq tables de referentiel sont varchar(100) en base (meme ecart, memes
 * raisons, que EcritureFilialeRequest).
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
            'libelle' => ['required', 'string', 'min:1', 'max:100'],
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
