<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * API-L1 PATCH /referentiels/{ressource}/{id}, schema
 * EcritureElementReferentielPartielle — RG-18, CA-24. actif=false est la
 * SEULE voie de retrait d'usage, portee ici (aucune route DELETE n'existe,
 * cf. routes/api.php).
 */
class EcritureElementReferentielPartielleRequest extends FormRequest
{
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
            'libelle' => ['sometimes', 'string', 'min:1', 'max:120'],
            'ordre' => ['sometimes', 'integer', 'min:0', 'max:32767'],
            'actif' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->all() === []) {
                $validator->errors()->add('_', 'Au moins un champ doit etre fourni.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [];
    }
}
