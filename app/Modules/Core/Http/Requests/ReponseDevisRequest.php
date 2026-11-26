<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

/**
 * API-L2 POST /devis/{id}/reponse, schemas ReponseDevis et
 * ReponseDevisAvecBonAccord — US-24. « reponse » n'est PAS restreint a
 * l'enum {accepte, refuse} ici : une valeur hors enum doit produire le 422
 * CODE reponse_devis_invalide publie par le contrat (liste fermee de codes,
 * ARCHI-L2), rendu par Modules\Core\Services\ReponseDevis::repondre() (deja
 * livre, non reecrit). Une regle Laravel 'in:accepte,refuse' ici
 * intercepterait la requete AVANT le service et rendrait un 422 SANS ce
 * code — un affaiblissement du contrat, pas un renfort.
 *
 * Amendement MOA du 17/09/2026 (docs/decisions.md, derniere ligne),
 * ReponseDevisAvecBonAccord.bon_accord (ET-09) :
 *   - FACULTATIF dans tous les cas (EF-11.15, « en option »).
 *   - N'EST ADMIS QUE SI reponse = accepte : 'prohibited_unless' rend un
 *     422 DE FORME, SANS code metier, sur un refus (regle ARB-L3-01, arrete
 *     avant le service).
 *   - Taille MAXIMUM 10 485 760 octets ('max:10240', en kilo-octets).
 *   - Type admis determine sur le CONTENU REELLEMENT DEVINE ('mimetypes',
 *     qui lit le fichier via finfo), jamais sur le Content-Type declare par
 *     la partie ni sur l'extension du nom envoye — les deux se falsifient.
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
            'bon_accord' => [
                'nullable',
                'prohibited_unless:reponse,accepte',
                'file',
                'max:10240',
                'mimetypes:application/pdf,image/jpeg,image/png',
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $date = $this->input('date');

            if ($date !== null && Carbon::parse($date)->isFuture()) {
                $validator->errors()->add('date', 'La date de réponse ne peut pas être dans le futur.');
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
            'bon_accord.prohibited_unless' => 'Le bon pour accord ne peut etre joint que si la reponse est "accepte".',
            'bon_accord.file' => 'Le bon pour accord doit etre un fichier.',
            'bon_accord.max' => 'Le bon pour accord depasse la taille maximale autorisee (10 Mo).',
            'bon_accord.mimetypes' => 'Le bon pour accord doit etre un PDF, un JPEG ou un PNG.',
        ];
    }
}
