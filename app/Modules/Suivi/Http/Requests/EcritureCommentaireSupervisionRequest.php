<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Mission BACKEND-suivi (13/10/2026) — POST /pistes/{id}/commentaires-
 * supervision, schema CommentaireSupervision. 'texte' REQUIS, NON VIDE.
 *
 * LONGUEUR : docs/schema-donnees.md ligne 538 documente le type « texte »
 * (colonne Postgres `text`, SANS BORNE), et AUCUNE RG/ARCHI ne fixe de
 * longueur maximale pour ce champ precis (a la difference du commentaire de
 * EcritureDecisionValidationRequest, dont le max:2000 est « recopie, non
 * invente » d'ARCHI-L4). La borne RETENUE ICI EST DONC UNE DECISION DE CETTE
 * MISSION, PAR ANALOGIE avec les autres champs de commentaire libre du
 * projet (ChangementStatutPisteRequest::commentaire,
 * EcritureDecisionValidationRequest::commentaire, tous deux max:2000) —
 * PAS une RG citee, A CONFIRMER (voir rapport de livraison).
 */
class EcritureCommentaireSupervisionRequest extends FormRequest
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
            'texte' => ['required', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'texte.required' => 'Le texte du commentaire est obligatoire.',
        ];
    }
}
