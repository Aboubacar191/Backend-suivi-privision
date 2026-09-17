<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Models\Contact;

/**
 * API-L2 PATCH /tiers/{id}, schema EcritureTiersPartielle. Tous les champs
 * sont facultatifs, au moins un est requis (minProperties: 1). statut,
 * code_client, converti_at, complete_pct et filiale_id sont REFUSES : les
 * transitions passent par /archiver, /convertir, /conversion/valider
 * uniquement (ADR-L2-04).
 */
class EcritureTiersPartielleRequest extends FormRequest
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
            'raison_sociale' => ['sometimes', 'string', 'min:2', 'max:200'],
            'groupe_appartenance' => ['sometimes', 'nullable', 'string', 'max:150'],
            'forme_juridique' => ['sometimes', 'nullable', 'string', 'max:50'],
            'capital' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'activite' => ['sometimes', 'nullable', 'string', 'max:200'],
            'rccm' => ['sometimes', 'nullable', 'string', 'max:50'],
            'compte_contribuable' => ['sometimes', 'nullable', 'string', 'max:50'],
            'adresse_geo' => ['sometimes', 'nullable', 'string', 'max:255'],
            'adresse_postale' => ['sometimes', 'nullable', 'string', 'max:255'],
            'ville' => ['sometimes', 'nullable', 'string', 'max:100'],
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:180'],
            'site_web' => ['sometimes', 'nullable', 'string', 'max:255'],
            'telephone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'fax' => ['sometimes', 'nullable', 'string', 'max:40'],
            'nb_filiales' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'nb_agences' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'date_creation' => ['sometimes', 'nullable', 'date'],
            'effectif' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'chiffre_affaires' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'actionnariat' => ['sometimes', 'nullable', 'string'],
            'titulaire_id' => ['sometimes', 'nullable', 'integer', 'min:1', $this->regleExiste('core.utilisateur')],
            'adresse_facturation' => ['sometimes', 'nullable', 'string', 'max:255'],
            'conditions_paiement' => ['sometimes', 'nullable', 'string', 'max:255'],
            'contact_facturation_id' => ['sometimes', 'nullable', 'integer', 'min:1', $this->regleExisteDansLePerimetre(Contact::class)],

            'statut' => ['prohibited'],
            'code_client' => ['prohibited'],
            'converti_at' => ['prohibited'],
            'complete_pct' => ['prohibited'],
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
            'statut.prohibited' => 'Le statut ne se modifie pas par ce chemin (ADR-L2-04).',
            'code_client.prohibited' => 'Le code client ne se modifie pas par ce chemin.',
            'filiale_id.prohibited' => 'La filiale ne se modifie pas par ce chemin.',
        ];
    }
}
