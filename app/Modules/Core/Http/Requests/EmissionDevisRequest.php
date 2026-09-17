<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

/**
 * API-L2 POST /devis/{id}/emettre, schema EmissionDevis — RG-13, CA-35.
 */
class EmissionDevisRequest extends FormRequest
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
            'mode_remise' => ['required', 'string', 'in:email,main_propre'],
            'date_emission' => ['nullable', 'date'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $dateEmission = $this->input('date_emission');

            if ($dateEmission !== null && Carbon::parse($dateEmission)->isFuture()) {
                $validator->errors()->add('date_emission', "La date d'emission ne peut pas etre dans le futur.");
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'mode_remise.required' => 'Le mode de remise est obligatoire.',
            'mode_remise.in' => 'Mode de remise invalide.',
        ];
    }
}
