<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;

/**
 * API-L1 PATCH /filiales/{id}, schema EcritureFilialePartielle — EF-1.1.
 * Tous les champs sont facultatifs, au moins un est requis.
 *
 * regleUnique() (Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable) :
 * cf. EcritureFilialeRequest pour la raison (Rule::unique('core_filiale', ...)
 * echoue sur une table qualifiee par schema PostgreSQL).
 */
class EcritureFilialePartielleRequest extends FormRequest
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
        $id = (int) $this->route('id');

        return [
            'code' => ['sometimes', 'string', 'min:2', 'max:10', $this->regleUnique('core_filiale', 'code', $id)],
            'raison_sociale' => ['sometimes', 'string', 'min:2', 'max:150'],
            'pays' => ['sometimes', 'string', 'size:2'],
            // ADDENDUM (mission BI dirigeant_groupe, 14/10/2026, decision
            // utilisateur explicite, docs/decisions.md) — core_filiale.ville
            // varchar(100) NULL.
            'ville' => ['sometimes', 'nullable', 'string', 'max:100'],
            'devise' => ['sometimes', 'string', 'size:3'],
            'rccm' => ['sometimes', 'nullable', 'string', 'max:50'],
            'compte_contribuable' => ['sometimes', 'nullable', 'string', 'max:50'],
            'adresse' => ['sometimes', 'nullable', 'string', 'max:255'],
            'telephone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:180'],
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
