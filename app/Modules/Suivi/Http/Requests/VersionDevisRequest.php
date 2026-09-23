<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * API-L4 POST /suivi/devis/{id}/version — « AUCUN CORPS DE REQUETE ». Ni
 * version, ni numero, ni parent_id ne sont acceptes : ce sont des
 * CONSEQUENCES calculees par Modules\Suivi\Services\VersionDevis, jamais des
 * entrees. Tout champ envoye est refuse en 422 de FORME, SANS code metier.
 *
 * Aucun nom de champ n'est connu a l'avance (l'operation n'en declare
 * aucun) : plutot que de lister des cles 'prohibited' au hasard, cette
 * FormRequest rejette CHAQUE cle presente dans le corps recu.
 */
class VersionDevisRequest extends FormRequest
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
        return [];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach (array_keys($this->all()) as $champ) {
                $validator->errors()->add((string) $champ, "Cette operation n'accepte aucun corps de requete.");
            }
        });
    }
}
