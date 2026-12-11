<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;

/**
 * Decision LLM Council D4 (16/11/2026) — validation du payload d'onboarding
 * atomique d'une filiale (filiale + modules + premier dirigeant dg_filiale).
 */
class OnboardingFilialeRequest extends FormRequest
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
            'filiale' => ['required', 'array'],
            'filiale.groupe_id' => ['required', 'integer', 'min:1', $this->regleExiste('core_groupe')],
            'filiale.code' => ['required', 'string', 'min:2', 'max:10', $this->regleUnique('core_filiale', 'code')],
            'filiale.raison_sociale' => ['required', 'string', 'min:2', 'max:150'],
            'filiale.pays' => ['required', 'string', 'size:2'],
            'filiale.ville' => ['nullable', 'string', 'max:100'],
            'filiale.devise' => ['nullable', 'string', 'size:3'],
            'filiale.rccm' => ['nullable', 'string', 'max:50'],
            'filiale.compte_contribuable' => ['nullable', 'string', 'max:50'],
            'filiale.adresse' => ['nullable', 'string', 'max:255'],
            'filiale.telephone' => ['nullable', 'string', 'max:40'],
            'filiale.email' => ['nullable', 'string', 'email', 'max:180'],

            'modules' => ['required', 'array', 'min:1'],
            'modules.*.module' => ['required', 'string', Rule::in(['suivi', 'pilotage'])],
            'modules.*.actif' => ['required', 'boolean'],

            'dirigeant' => ['required', 'array'],
            'dirigeant.nom' => ['required', 'string', 'min:2', 'max:100'],
            'dirigeant.prenom' => ['required', 'string', 'min:2', 'max:100'],
            'dirigeant.email' => ['required', 'string', 'email', 'max:180', $this->regleUnique('core_utilisateur', 'email')],
            'dirigeant.telephone' => ['nullable', 'string', 'max:40'],
            'dirigeant.fonction' => ['nullable', 'string', 'max:120'],
        ];
    }
}
