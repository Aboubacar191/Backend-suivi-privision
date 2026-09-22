<?php

namespace Modules\Pilotage\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Core\Models\Activite;

/**
 * API-L5 POST /pilotage/pistes/{id}/evaluations, schema EcritureEvaluation
 * (EF-P4.4, EF-P4.5, EF-P4.9). 'score', 'grille_id', 'date', 'filiale_id',
 * 'auteur_id' NE SONT PAS ACCEPTES : CALCULES par Pilotage\Services\
 * Evaluation, jamais saisis.
 *
 * « exactement une option par critere » et « une option appartient a son
 * critere ET a la grille active » sont des contraintes de CHEMIN sans filet
 * en base, portees par le SERVICE ('critere_non_renseigne',
 * 'option_hors_grille' — 422 AVEC code) : cette FormRequest ne verifie QUE
 * le doublon de critere_id dans le tableau soumis (forme, sans code).
 */
class EcritureEvaluationRequest extends FormRequest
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
            'options' => ['required', 'array', 'min:1'],
            'options.*.critere_id' => ['required', 'integer', 'min:1'],
            'options.*.option_id' => ['required', 'integer', 'min:1'],
            'commentaire' => ['nullable', 'string', 'max:2000'],
            'activite_declenchante_id' => ['nullable', 'integer', 'min:1', $this->regleActiviteDeCettePiste()],

            'score' => ['prohibited'],
            'grille_id' => ['prohibited'],
            'date' => ['prohibited'],
            'filiale_id' => ['prohibited'],
            'auteur_id' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $options = (array) $this->input('options', []);

            $critereIds = array_values(array_filter(array_map(
                static fn (mixed $option): mixed => is_array($option) ? ($option['critere_id'] ?? null) : null,
                $options,
            ), static fn (mixed $id): bool => $id !== null));

            if (count($critereIds) !== count(array_unique($critereIds))) {
                $validator->errors()->add('options', 'Un meme critere ne peut etre renseigne qu\'une seule fois (EF-P4.4).');
            }
        });
    }

    /**
     * EF-P4.5 — « activite de CETTE piste a l'origine de l'evaluation ».
     * Inexistante, hors filiale, ou rattachee a une AUTRE piste : 422 DE
     * FORME.
     */
    private function regleActiviteDeCettePiste(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $pisteId = $this->route('id');

            if ($pisteId === null || ! is_numeric($value)) {
                return;
            }

            $activite = Activite::query()->find((int) $value);

            if ($activite === null || (int) $activite->piste_id !== (int) $pisteId) {
                $fail("L'activite declenchante doit appartenir a cette piste (EF-P4.5).");
            }
        };
    }
}
