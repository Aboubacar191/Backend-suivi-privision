<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\OrigineContact;
use Modules\Core\Models\Piste;

/**
 * API-L2 PATCH /pistes/{id}, schema EcriturePistePartielle. statut et
 * porteur_id sont REFUSES (422, meme convention que 'actif' sur
 * PATCH /utilisateurs/{id} en L1) : ils ont chacun leur propre chemin
 * dedie (POST /pistes/{id}/statut, POST /pistes/{id}/porteur), seul
 * emetteur des evenements et seul garant de la carte de transitions.
 */
class EcriturePistePartielleRequest extends FormRequest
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
            'intitule' => ['sometimes', 'string', 'min:3', 'max:200'],
            'besoin' => ['sometimes', 'nullable', 'string'],
            'budget_alloue' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'contraintes' => ['sometimes', 'nullable', 'string'],
            'date_decision_estimee' => ['sometimes', 'nullable', 'date'],
            'premier_contact_nom' => ['sometimes', 'nullable', 'string', 'max:150'],
            'premier_contact_fonction' => ['sometimes', 'nullable', 'string', 'max:120'],
            'premier_contact_pouvoir' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:5'],
            'date_premier_contact' => ['sometimes', 'nullable', 'date'],
            'concurrence' => ['sometimes', 'string', 'in:oui,non,inconnu'],
            'origine_contact_id' => ['sometimes', 'nullable', 'integer', 'min:1', $this->regleExisteDansLePerimetre(OrigineContact::class)],
            'categories_solution_ids' => ['sometimes', 'array'],
            'categories_solution_ids.*' => ['integer', 'min:1', 'distinct', $this->regleExisteDansLePerimetre(CategorieSolution::class)],
            'co_commerciaux_ids' => ['sometimes', 'array'],
            'co_commerciaux_ids.*' => ['integer', 'min:1', 'distinct', $this->regleExiste('core_utilisateur')],
            'archive' => ['sometimes', 'boolean'],

            'statut' => ['prohibited'],
            'porteur_id' => ['prohibited'],
            'filiale_id' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->all() === []) {
                $validator->errors()->add('_', 'Au moins un champ doit etre fourni.');
            }

            $coCommerciaux = $this->input('co_commerciaux_ids');

            if (! is_array($coCommerciaux)) {
                return;
            }

            $piste = Piste::query()->find($this->route('id'));

            if ($piste !== null && in_array($piste->porteur_id, $coCommerciaux, false)) {
                $validator->errors()->add('co_commerciaux_ids', 'Le porteur ne peut pas figurer parmi les co-commerciaux (RG-02).');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'statut.prohibited' => 'Le statut ne se modifie pas par ce chemin : utiliser POST /pistes/{id}/statut.',
            'porteur_id.prohibited' => 'Le porteur ne se modifie pas par ce chemin : utiliser POST /pistes/{id}/porteur.',
        ];
    }
}
