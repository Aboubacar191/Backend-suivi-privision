<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Audit du 2026-12-07 (audit admin_groupe) — POST /groupe/logo. MEME PATRON
 * EXACT QUE EcritureLogoFilialeRequest (lu avant d'ecrire cette classe) :
 * UN SEUL CHAMP, 'logo' (UploadedFile), image/png ou image/jpeg uniquement,
 * 2 Mo maximum (borne raisonnable choisie ici, pas une valeur du cahier des
 * charges). Type admis determine sur le CONTENU REELLEMENT DEVINE
 * ('mimetypes'), jamais sur le Content-Type declare ni l'extension du nom
 * envoye.
 *
 * L'autorisation (admin_groupe uniquement, GroupePolicy::update) est
 * verifiee par le controleur, pas ici (Zero Trust).
 */
class EcritureLogoGroupeRequest extends FormRequest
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
            'logo' => [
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
            'logo.required' => 'Le logo est obligatoire.',
            'logo.file' => 'Le logo doit etre un fichier.',
            'logo.max' => 'Le logo depasse la taille maximale autorisee (2 Mo).',
            'logo.mimetypes' => 'Le logo doit etre une image PNG ou JPEG.',
        ];
    }
}
