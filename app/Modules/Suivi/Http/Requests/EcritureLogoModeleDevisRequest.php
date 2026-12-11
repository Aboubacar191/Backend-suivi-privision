<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /filiales/{id}/modele-devis/logo — mission dev-backend (ecran 95
 * « Modele de devis »). UN SEUL CHAMP, 'logo' (UploadedFile) : image/png ou
 * image/jpeg UNIQUEMENT, le PDF est REFUSE ici (ce n'est pas un bon pour
 * accord).
 *
 * Taille MAXIMUM 2048 Ko (2 Mo) — BORNE RAISONNABLE CHOISIE ICI, PAS UNE
 * VALEUR DU CAHIER DES CHARGES (aucune colonne ni EF ne fixe de taille
 * maximale pour un logo) : un logo n'a pas besoin de plus pour un en-tete
 * de document PDF.
 *
 * Type admis determine sur le CONTENU REELLEMENT DEVINE ('mimetypes', qui
 * lit le fichier via finfo), jamais sur le Content-Type declare par la
 * partie ni sur l'extension du nom envoye — meme regle que
 * Modules\Core\Http\Requests\ReponseDevisRequest.
 */
class EcritureLogoModeleDevisRequest extends FormRequest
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
