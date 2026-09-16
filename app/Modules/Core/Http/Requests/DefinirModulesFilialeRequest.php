<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * API-L1 PUT /filiales/{id}/modules — US-14. admin_groupe uniquement
 * (verifie par le controleur, ModuleFilialePolicy::gerer).
 */
class DefinirModulesFilialeRequest extends FormRequest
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
            'modules' => ['required', 'array', 'min:1', 'max:2'],
            'modules.*.module' => ['required', 'string', Rule::in(['suivi', 'pilotage']), 'distinct'],
            'modules.*.actif' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'modules.required' => 'La liste des modules est obligatoire.',
            'modules.*.module.in' => 'Le module doit etre suivi ou pilotage.',
            'modules.*.module.distinct' => 'Un module ne peut apparaitre plus dune fois.',
            'modules.*.actif.required' => "L'etat actif est obligatoire pour chaque module.",
        ];
    }
}
