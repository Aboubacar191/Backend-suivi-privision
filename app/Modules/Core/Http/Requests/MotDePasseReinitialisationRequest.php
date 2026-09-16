<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * API-L1 /auth/mot-de-passe/reinitialisation — EF-1.5, ET-05. Route
 * publique. La politique de complexite (Password::defaults(), CoreServiceProvider)
 * s'applique ici au meme titre qu'a la creation d'un compte.
 */
class MotDePasseReinitialisationRequest extends FormRequest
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
            'jeton_reinitialisation' => ['required', 'string', 'max:255'],
            'mot_de_passe' => ['required', 'string', 'confirmed', Password::defaults()],
            'mot_de_passe_confirmation' => ['required', 'string', 'min:12', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => "L'adresse e-mail est obligatoire.",
            'jeton_reinitialisation.required' => 'Le jeton de reinitialisation est obligatoire.',
            'mot_de_passe.required' => 'Le mot de passe est obligatoire.',
            'mot_de_passe.confirmed' => 'La confirmation du mot de passe ne correspond pas.',
            'mot_de_passe_confirmation.required' => 'La confirmation du mot de passe est obligatoire.',
        ];
    }
}
