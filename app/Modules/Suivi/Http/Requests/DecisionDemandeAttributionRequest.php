<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * API-L3 POST /suivi/demandes-attribution/{id}/decision, schema
 * DecisionDemandeAttribution — ARB-L3-06, EF-5.7. statut, decideur_id et
 * decide_at NE SONT PAS ACCEPTES : le decideur est l'utilisateur
 * authentifie, decide_at est un moment systeme.
 *
 * motif_decision : OBLIGATOIRE ET NON VIDE si decision vaut 'refusee'
 * (aucun statut 'annulee' ni 'caduque' n'existe, RG-22), FACULTATIF si
 * 'approuvee'. Regle de FORME (le service accepte ?string $motif = null,
 * signature inchangee).
 */
class DecisionDemandeAttributionRequest extends FormRequest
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
            'decision' => ['required', 'string', 'in:approuvee,refusee'],
            'motif_decision' => ['nullable', 'string', 'max:255'],

            'statut' => ['prohibited'],
            'decideur_id' => ['prohibited'],
            'decide_at' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->input('decision') === 'refusee' && trim((string) $this->input('motif_decision')) === '') {
                $validator->errors()->add('motif_decision', 'Le motif est obligatoire pour un refus.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'decision.required' => 'La decision est obligatoire.',
            'decision.in' => "La decision doit valoir 'approuvee' ou 'refusee'.",
        ];
    }
}
