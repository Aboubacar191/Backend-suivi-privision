<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;

/**
 * API-L1 PATCH /utilisateurs/{id}, schema EcritureUtilisateurPartielle —
 * EF-1.3. « actif N'EST PAS acceptable ici : ... Un actif transmis rend
 * 422 » — porte par la regle 'prohibited', pas par une verification
 * manuelle dans le controleur (Zero Trust : la regle vit dans la couche de
 * validation).
 */
class EcritureUtilisateurPartielleRequest extends FormRequest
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
            'nom' => ['sometimes', 'string', 'min:1', 'max:100'],
            'prenom' => ['sometimes', 'string', 'min:1', 'max:100'],
            'email' => ['sometimes', 'string', 'email', 'max:180'],
            'telephone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'fonction' => ['sometimes', 'nullable', 'string', 'max:120'],
            'filiale_id' => ['sometimes', 'nullable', 'integer', 'min:1', $this->regleExiste('core.filiale')],
            'equipe_id' => ['sometimes', 'nullable', 'integer', 'min:1', $this->regleExiste('core.equipe')],
            'roles' => ['sometimes', 'array', 'min:1'],
            'roles.*' => [
                'string',
                Rule::in(['admin_groupe', 'dirigeant_groupe', 'dg_filiale', 'responsable_commercial', 'commercial']),
            ],
            'taux_remise_max' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'actif' => ['prohibited'],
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
        return [
            'actif.prohibited' => 'La desactivation passe par POST /utilisateurs/{id}/desactiver, pas par cette route.',
        ];
    }
}
