<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * PATCH /referentiels/textes-types/{id} — modification partielle (mission
 * dev-backend, ecran 96 « Textes types »). cle ET/OU contenu, AU MOINS UN
 * des deux requis (422 de forme sinon) — meme discipline que
 * EcritureParametreFilialeRequest.
 *
 * MEMES CONTRAINTES DE FORME QUE EcritureTexteTypeRequest, rendues
 * facultatives ('sometimes').
 */
class EcritureTexteTypePartielleRequest extends FormRequest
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
            'cle' => ['sometimes', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/'],
            'contenu' => ['sometimes', 'string'],

            'filiale_id' => ['prohibited'],
            'created_by' => ['prohibited'],
            'updated_by' => ['prohibited'],
            'id' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->all() === []) {
                $validator->errors()->add('_', 'Au moins un champ (cle ou contenu) doit etre fourni.');
            }

            if ($this->has('contenu')) {
                $contenu = $this->input('contenu');

                if (is_string($contenu) && trim($contenu) === '') {
                    $validator->errors()->add('contenu', 'Le contenu ne peut pas etre vide.');
                }
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'cle.regex' => "La cle ne peut contenir que des minuscules, chiffres et underscores (ex. 'conditions_paiement').",
        ];
    }
}
