<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Decision LLM Council D1 (16/11/2026) — validation du televersement d'un
 * document de piste (PDF, JPEG, PNG, GIF, WEBP, max 20 Mo).
 */
class EcritureDocumentPisteRequest extends FormRequest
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
            'fichier' => [
                'required',
                'file',
                'mimetypes:application/pdf,image/jpeg,image/png,image/gif,image/webp',
                'max:20480',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'fichier.required' => 'Un fichier est obligatoire.',
            'fichier.file' => 'Le champ fichier doit etre un fichier valide.',
            'fichier.mimetypes' => 'Formats acceptes : PDF, JPEG, PNG, GIF, WEBP.',
            'fichier.max' => 'Le fichier ne doit pas depasser 20 Mo.',
        ];
    }
}
