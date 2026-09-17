<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

/**
 * API-L2 POST /devis/{id}/reponse, schema ReponseDevis — US-24. « reponse »
 * n'est PAS restreint a l'enum {accepte, refuse} ici : une valeur hors
 * enum doit produire le 422 CODE reponse_devis_invalide publie par le
 * contrat (liste fermee de codes, ARCHI-L2), rendu par
 * Modules\Core\Services\ReponseDevis::repondre() (deja livre, non reecrit).
 * Une regle Laravel 'in:accepte,refuse' ici intercepterait la requete AVANT
 * le service et rendrait un 422 SANS ce code — un affaiblissement du
 * contrat, pas un renfort.
 */
class ReponseDevisRequest extends FormRequest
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
            'reponse' => ['required', 'string'],
            'date' => ['nullable', 'date'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $date = $this->input('date');

            if ($date !== null && Carbon::parse($date)->isFuture()) {
                $validator->errors()->add('date', 'La date de reponse ne peut pas etre dans le futur.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reponse.required' => 'La reponse est obligatoire.',
        ];
    }
}
