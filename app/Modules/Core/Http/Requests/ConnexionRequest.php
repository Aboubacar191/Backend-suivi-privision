<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * API-L1 /auth/connexion — US-11, CA-11, CA-12. Route publique
 * (security: []) : authorize() ne verifie donc aucun droit, seule la forme
 * du corps est validee ici (Zero Trust, CLAUDE.md § regle 3).
 */
class ConnexionRequest extends FormRequest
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
            'email' => ['required', 'string', 'email', 'max:180'],
            'mot_de_passe' => ['required', 'string', 'min:12', 'max:255'],
            'nom_appareil' => ['nullable', 'string', 'max:120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => "L'adresse e-mail est obligatoire.",
            'email.email' => "L'adresse e-mail n'est pas valide.",
            'mot_de_passe.required' => 'Le mot de passe est obligatoire.',
            'mot_de_passe.min' => 'Le mot de passe doit contenir au moins :min caracteres.',
        ];
    }
}
