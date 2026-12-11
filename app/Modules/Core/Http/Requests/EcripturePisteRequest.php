<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\OrigineContact;
use Modules\Core\Models\Tiers;

/**
 * API-L2 POST /pistes, schema EcriturePiste — RG-02, US-22. statut, archive,
 * motif_id et filiale_id ne sont PAS acceptes : la piste nait en
 * qualification, non archivee, sans motif.
 *
 * tiers_id est verifie via Modules\Core\Models\Tiers (Global Scope de
 * filiale), jamais via DB::table : un tiers d'une autre filiale rend la
 * meme erreur qu'un tiers inexistant (CA-41). porteur_id et
 * co_commerciaux_ids.* restent verifies par existence SEULE (core_utilisateur
 * n'a pas de Global Scope, ADR-L1-04) : l'appartenance a la filiale de la
 * piste est verifiee par Modules\Core\Services\AffectationPiste (422, pas
 * 403, pour ne pas reveler l'existence d'un utilisateur hors perimetre).
 */
class EcripturePisteRequest extends FormRequest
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
            'tiers_id' => ['required', 'integer', 'min:1', $this->regleExisteDansLePerimetre(Tiers::class)],
            'intitule' => ['required', 'string', 'min:3', 'max:200'],
            'porteur_id' => ['required', 'integer', 'min:1', $this->regleExiste('core_utilisateur')],
            'co_commerciaux_ids' => ['sometimes', 'array'],
            'co_commerciaux_ids.*' => ['integer', 'min:1', 'distinct', $this->regleExiste('core_utilisateur')],
            'besoin' => ['nullable', 'string'],
            'budget_alloue' => ['nullable', 'integer', 'min:0'],
            'contraintes' => ['nullable', 'string'],
            'date_decision_estimee' => ['nullable', 'date'],
            'premier_contact_nom' => ['nullable', 'string', 'max:150'],
            'premier_contact_fonction' => ['nullable', 'string', 'max:120'],
            'premier_contact_pouvoir' => ['nullable', 'integer', 'min:1', 'max:5'],
            'date_premier_contact' => ['nullable', 'date'],
            'concurrence' => ['sometimes', 'string', 'in:oui,non,inconnu'],
            'origine_contact_id' => ['nullable', 'integer', 'min:1', $this->regleExisteDansLePerimetre(OrigineContact::class)],
            'categories_solution_ids' => ['sometimes', 'array'],
            'categories_solution_ids.*' => ['integer', 'min:1', 'distinct', $this->regleExisteDansLePerimetre(CategorieSolution::class)],

            'statut' => ['prohibited'],
            'archive' => ['prohibited'],
            'motif_id' => ['prohibited'],
            'filiale_id' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $porteurId = $this->integer('porteur_id');
            $coCommerciaux = $this->input('co_commerciaux_ids', []);

            if ($porteurId > 0 && is_array($coCommerciaux) && in_array($porteurId, $coCommerciaux, false)) {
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
            'tiers_id.required' => 'Le tiers est obligatoire.',
            'intitule.required' => "L'intitule de la piste est obligatoire.",
            'porteur_id.required' => 'Le porteur est obligatoire (RG-02).',
            'statut.prohibited' => 'Le statut n\'est pas modifiable a la creation : une piste nait toujours en qualification.',
        ];
    }
}
