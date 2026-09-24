<?php

namespace Modules\Pilotage\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * API-L6 POST /pilotage/hypotheses/{id}/valider, schema
 * DecisionValidationJeu (ADR-L6-04). Le corps est { decision } et RIEN
 * D'AUTRE : un 'commentaire' ou un 'motif' (AMB-L6-02) est un 422 DE FORME.
 *
 * AUCUN 422 METIER ICI : le seul code metier de cette operation,
 * 'periode_chevauchante', est jete par Modules\Pilotage\Services\
 * CycleVieJeuHypotheses::valider() (ARB-L6-02, ARB-L6-03, FIX-L6-08).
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
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $champsInattendus = array_diff(array_keys($this->all()), ['decision']);

            if ($champsInattendus !== []) {
                $validator->errors()->add(
                    'body',
                    'Cette operation n\'accepte que le champ decision (AMB-L6-02) : '.implode(', ', $champsInattendus).' non attendu(s).'
                );
            }
        });
    }
}
