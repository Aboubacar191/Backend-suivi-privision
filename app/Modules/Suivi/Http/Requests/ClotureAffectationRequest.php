<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * API-L3 POST /suivi/affectations/{id}/cloturer, schema ClotureAffectation
 * — RG-22. DEUX VALEURS SEULEMENT pour 'resultat' : 'reaffectee' est
 * terminal mais ne s'atteint que par POST /suivi/affectations/{id}/reaffecter
 * — hors enum ici, 422 de forme SANS code, la FormRequest l'arrete avant le
 * service (ARCHI-L3 conventions.regle_du_code_d_erreur).
 */
class ClotureAffectationRequest extends FormRequest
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
            'resultat' => ['required', 'string', 'in:cloturee_succes,cloturee_sans_suite'],
            'motif' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'resultat.required' => 'Le resultat de la cloture est obligatoire.',
            'resultat.in' => "Le resultat doit valoir 'cloturee_succes' ou 'cloturee_sans_suite'.",
        ];
    }
}
