<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * API-L1 POST /filiales/{id}/logo — decision utilisateur directe du
 * 22/10/2026 (docs/decisions.md). UN SEUL CHAMP, 'logo' (UploadedFile) :
 * image/png ou image/jpeg UNIQUEMENT.
 *
 * Taille MAXIMUM 2048 Ko (2 Mo) — BORNE RAISONNABLE CHOISIE ICI, PAS UNE
 * VALEUR DU CAHIER DES CHARGES, meme choix que
 * Modules\Suivi\Http\Requests\EcritureLogoModeleDevisRequest.
 *
 * Type admis determine sur le CONTENU REELLEMENT DEVINE ('mimetypes', qui
 * lit le fichier via finfo), jamais sur le Content-Type declare par la
 * partie ni sur l'extension du nom envoye.
 *
 * L'autorisation (admin_groupe uniquement, FilialePolicy::update) est
 * verifiee par le controleur, pas ici (Zero Trust : cette classe ne valide
 * QUE la forme du corps).
 */
class EcritureLogoFilialeRequest extends FormRequest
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
