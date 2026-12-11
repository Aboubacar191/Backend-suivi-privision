<?php

namespace Modules\Pilotage\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * API-L6 POST /pilotage/hypotheses/{id}/valider, schema
 * DecisionValidationJeu (ADR-L6-04, AMB-L6-02 RESOLUE le 25/10/2026,
 * decision utilisateur). Le corps est { decision, commentaire? } et RIEN
 * D'AUTRE : tout autre champ reste un 422 DE FORME.
 *
 * 'commentaire' est FACULTATIF sur decision = 'approuve' (le DG peut
 * valider sans un mot, comme avant AMB-L6-02) et OBLIGATOIRE sur
 * decision = 'rejete' (motiver un refus est desormais exige — la maquette
 * 18_rejet_hypotheses.png l'affiche comme « Points a corriger
 * (obligatoire) »). AUCUN 422 METIER ICI : le seul code metier de cette
 * operation, 'periode_chevauchante', est jete par Modules\Pilotage\
 * Services\CycleVieJeuHypotheses::valider() (ARB-L6-02, ARB-L6-03,
 * FIX-L6-08).
 */
class ValiderJeuHypothesesRequest extends FormRequest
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
            'decision' => ['required', 'string', 'in:approuve,rejete'],
            // SANS 'sometimes' : avec lui, Validator::passesOptionalCheck()
            // aurait neutralise 'required_if' des que le champ est absent du
            // corps — exactement le cas d'un rejet envoye SANS commentaire,
            // celui que cette regle existe pour refuser. 'nullable' suffit
            // deja a rendre le champ facultatif quand decision = 'approuve'.
            'commentaire' => ['nullable', 'string', 'max:2000', 'required_if:decision,rejete'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $champsInattendus = array_diff(array_keys($this->all()), ['decision', 'commentaire']);

            if ($champsInattendus !== []) {
                $validator->errors()->add(
                    'body',
                    'Cette operation n\'accepte que les champs decision et commentaire : '.implode(', ', $champsInattendus).' non attendu(s).'
                );
            }
        });
    }
}
