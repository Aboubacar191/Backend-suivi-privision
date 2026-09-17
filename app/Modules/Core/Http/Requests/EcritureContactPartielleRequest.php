<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Models\FonctionDecisionnelle;

/**
 * API-L2 PATCH /contacts/{id}, schema EcritureContactPartielle. tiers_id est
 * REFUSE : deplacer un contact changerait le titulaire d'un historique
 * d'activites, et potentiellement de filiale. La desactivation
 * (actif=false) refusee si ce contact est le contact de facturation d'un
 * tiers (RG-25) est verifiee par Modules\Core\Services\ServiceContact, pas
 * ici (elle exige un 409 code, hors de la portee d'une FormRequest).
 */
class EcritureContactPartielleRequest extends FormRequest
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
            'prenom' => ['sometimes', 'nullable', 'string', 'max:100'],
            'fonction' => ['sometimes', 'nullable', 'string', 'max:120'],
            'telephone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:180'],
            'fonction_decisionnelle_id' => ['sometimes', 'nullable', 'integer', 'min:1', $this->regleExisteDansLePerimetre(FonctionDecisionnelle::class)],
            'actif' => ['sometimes', 'boolean'],

            'tiers_id' => ['prohibited'],
            'filiale_id' => ['prohibited'],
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
            'tiers_id.prohibited' => 'Le tiers ne se modifie pas par ce chemin.',
        ];
    }
}
