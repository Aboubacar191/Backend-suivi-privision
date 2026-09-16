<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;

/**
 * API-L1 POST /utilisateurs, schema EcritureUtilisateur — EF-1.3, US-12.
 *
 * L'unicite de l'e-mail (409, pas 422 — API-L1 § EcritureUtilisateur)
 * N'EST PAS verifiee ici : le contrat la classe en conflit metier, pas en
 * erreur de validation. Le controleur traduit la contrainte UNIQUE de base
 * (core.utilisateur, index sur lower(email)) en 409 code EF-1.3.
 *
 * telephone/fonction bornes a 40/120 (BUG-L1-05, QA-L1 iteration 1) :
 * core.utilisateur.telephone et .fonction ont ete elargies par
 * database/migrations/core/2026_09_16_000031_elargir_longueurs_conformes_a_api_l1.php
 * pour rejoindre le maxLength du contrat OpenAPI gele.
 */
class EcritureUtilisateurRequest extends FormRequest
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
            'prenom' => ['required', 'string', 'min:1', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:180'],
            'telephone' => ['nullable', 'string', 'max:40'],
            'fonction' => ['nullable', 'string', 'max:120'],
            'filiale_id' => ['nullable', 'integer', 'min:1', $this->regleExiste('core.filiale'), 'required_with:equipe_id'],
            'equipe_id' => ['nullable', 'integer', 'min:1', $this->regleExiste('core.equipe')],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => [
                'string',
                Rule::in(['admin_groupe', 'dirigeant_groupe', 'dg_filiale', 'responsable_commercial', 'commercial']),
            ],
            'taux_remise_max' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'nom.required' => 'Le nom est obligatoire.',
            'prenom.required' => 'Le prenom est obligatoire.',
            'email.required' => "L'adresse e-mail est obligatoire.",
            'filiale_id.required_with' => "La filiale est obligatoire des lors qu'une equipe est renseignee.",
            'roles.required' => 'Au moins un role est obligatoire.',
            'roles.*.in' => 'Role invalide.',
        ];
    }
}
