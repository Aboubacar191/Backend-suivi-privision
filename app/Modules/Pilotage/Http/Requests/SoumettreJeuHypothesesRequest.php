<?php

namespace Modules\Pilotage\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * API-L6 POST /pilotage/hypotheses/{id}/soumettre (EF-P6.5). LE CORPS EST
 * VIDE : aucun champ n'est accepte, tout corps non vide est un 422 DE
 * FORME. AUCUN 422 METIER n'est publie sur cette operation (les trois
 * sommes et les quatre controles de completude ont deja ete verifies a
 * l'ecriture de l'agregat, et le gel garantit qu'ils sont encore vrais).
 */
class SoumettreJeuHypothesesRequest extends FormRequest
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
            if ($this->all() !== []) {
                $validator->errors()->add('body', 'Cette operation n\'accepte aucun champ dans le corps de la requete.');
            }
        });
    }
}
