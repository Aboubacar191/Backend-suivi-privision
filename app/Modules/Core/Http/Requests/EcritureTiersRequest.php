<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;

/**
 * API-L2 POST /tiers, schema EcritureTiers — RG-21, US-21, CA-31, CA-32.
 * statut, code_client, converti_at, complete_pct et filiale_id ne sont PAS
 * acceptes : 'prohibited' rend 422 si l'appelant les soumet quand meme.
 */
class EcritureTiersRequest extends FormRequest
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
            'raison_sociale' => ['required', 'string', 'min:2', 'max:200'],
            'groupe_appartenance' => ['nullable', 'string', 'max:150'],
            'forme_juridique' => ['nullable', 'string', 'max:50'],
            'capital' => ['nullable', 'integer', 'min:0'],
            'activite' => ['nullable', 'string', 'max:200'],
            'rccm' => ['nullable', 'string', 'max:50'],
            'compte_contribuable' => ['nullable', 'string', 'max:50'],
            'adresse_geo' => ['nullable', 'string', 'max:255'],
            'adresse_postale' => ['nullable', 'string', 'max:255'],
            'ville' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'string', 'email', 'max:180'],
            'site_web' => ['nullable', 'string', 'max:255'],
            'telephone' => ['nullable', 'string', 'max:40'],
            'fax' => ['nullable', 'string', 'max:40'],
            'nb_filiales' => ['nullable', 'integer', 'min:0'],
            'nb_agences' => ['nullable', 'integer', 'min:0'],
            'date_creation' => ['nullable', 'date'],
            'effectif' => ['nullable', 'integer', 'min:0'],
            'chiffre_affaires' => ['nullable', 'integer', 'min:0'],
            'actionnariat' => ['nullable', 'string'],
            'titulaire_id' => ['nullable', 'integer', 'min:1', $this->regleExiste('core.utilisateur')],
            'confirmer_doublon' => ['sometimes', 'boolean'],

            // API-L2 : « statut et code_client ne sont pas acceptes en
            // entree » — refuses explicitement plutot que silencieusement
            // ignores (une valeur soumise et tue serait une illusion de
            // controle pour l'appelant).
            'statut' => ['prohibited'],
            'code_client' => ['prohibited'],
            'converti_at' => ['prohibited'],
            'complete_pct' => ['prohibited'],
            'filiale_id' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'raison_sociale.required' => 'La raison sociale est obligatoire.',
            'statut.prohibited' => 'Le statut n\'est pas modifiable a la creation : un tiers nait toujours prospect.',
            'code_client.prohibited' => 'Le code client est attribue a la conversion, jamais saisi.',
            'filiale_id.prohibited' => 'La filiale est deduite du contexte, jamais saisie.',
        ];
    }
}
