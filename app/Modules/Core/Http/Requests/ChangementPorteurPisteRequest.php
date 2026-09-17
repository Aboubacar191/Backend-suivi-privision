<?php

namespace Modules\Core\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

/**
 * API-L2 POST /pistes/{id}/porteur, schema ChangementPorteurPiste — RG-02,
 * CA-33. « Utilisateur ACTIF de la filiale de la piste. Un utilisateur
 * desactive ou d'une autre filiale rend 422. » L'appartenance a la filiale
 * est verifiee par Modules\Core\Services\AffectationPiste (422
 * UtilisateurHorsFiliale) ; l'etat ACTIF, lui, n'a pas d'autre gardien : il
 * est verifie ICI, en 422 de forme, faute d'un code metier dedie dans la
 * liste fermee d'ARCHI-L2.
 */
class ChangementPorteurPisteRequest extends FormRequest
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
            'porteur_id' => ['required', 'integer', 'min:1', $this->regleUtilisateurActif()],
            'transferer_co_commerciaux' => ['sometimes', 'boolean'],
        ];
    }

    private function regleUtilisateurActif(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! DB::table('core.utilisateur')->where('id', $value)->where('actif', true)->exists()) {
                $fail("Le porteur designe n'existe pas ou n'est plus actif.");
            }
        };
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'porteur_id.required' => 'Le nouveau porteur est obligatoire.',
        ];
    }
}
