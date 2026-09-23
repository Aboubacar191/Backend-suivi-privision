<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * API-L4 POST /suivi/devis/{id}/soumettre — « AUCUN CORPS DE REQUETE : la
 * soumission ne porte aucune donnee, tout est deja sur le devis. » Le
 * niveau requis, le numero et le statut d'arrivee sont des CONSEQUENCES
 * calculees par Modules\Suivi\Services\CircuitValidationDevis, jamais des
 * entrees.
 *
 * Meme patron que Modules\Suivi\Http\Requests\VersionDevisRequest : aucun
 * nom de champ n'est connu a l'avance, donc CHAQUE cle presente dans le
 * corps recu est refusee plutot que de lister des 'prohibited' au hasard.
 */
class SoumissionDevisRequest extends FormRequest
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
