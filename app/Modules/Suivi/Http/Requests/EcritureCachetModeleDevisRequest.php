<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /filiales/{id}/modele-devis/cachet — SPEC-DEVIS-2026-0001 (2026-10-09).
 * MIROIR EXACT DE Modules\Suivi\Http\Requests\EcritureLogoModeleDevisRequest :
 * UN SEUL CHAMP, 'cachet' (UploadedFile), image/png ou image/jpeg
 * UNIQUEMENT.
 *
 * Taille MAXIMUM 2048 Ko (2 Mo) — MEME BORNE RAISONNABLE QUE LE LOGO, PAS UNE
 * VALEUR DU CAHIER DES CHARGES.
 *
 * Type admis determine sur le CONTENU REELLEMENT DEVINE ('mimetypes', qui
 * lit le fichier via finfo), jamais sur le Content-Type declare par la
 * partie ni sur l'extension du nom envoye.
 */
class EcritureCachetModeleDevisRequest extends FormRequest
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
            'cachet' => [
                'required',
                'file',
                'max:2048',
                'mimetypes:image/png,image/jpeg',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'cachet.required' => 'Le cachet est obligatoire.',
            'cachet.file' => 'Le cachet doit etre un fichier.',
            'cachet.max' => 'Le cachet depasse la taille maximale autorisee (2 Mo).',
            'cachet.mimetypes' => 'Le cachet doit etre une image PNG ou JPEG.',
        ];
    }
}
