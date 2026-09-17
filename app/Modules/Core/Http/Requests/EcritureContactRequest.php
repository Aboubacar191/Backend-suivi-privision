<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Models\FonctionDecisionnelle;

/**
 * API-L2 POST /tiers/{id}/contacts, schema EcritureContact. tiers_id et
 * filiale_id ne sont PAS acceptes : le tiers du chemin est la SEULE source,
 * ce qui rend structurellement impossible de rattacher un contact a un
 * tiers d'une autre filiale.
 */
class EcritureContactRequest extends FormRequest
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
            'nom' => ['required', 'string', 'min:1', 'max:100'],
            'prenom' => ['nullable', 'string', 'max:100'],
            'fonction' => ['nullable', 'string', 'max:120'],
            'telephone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'string', 'email', 'max:180'],
            'fonction_decisionnelle_id' => ['nullable', 'integer', 'min:1', $this->regleExisteDansLePerimetre(FonctionDecisionnelle::class)],

            'tiers_id' => ['prohibited'],
            'filiale_id' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'nom.required' => 'Le nom du contact est obligatoire.',
            'tiers_id.prohibited' => 'Le tiers est deduit du chemin, jamais saisi.',
        ];
    }
}
