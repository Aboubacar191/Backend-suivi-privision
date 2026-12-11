<?php

namespace Modules\Pilotage\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Pilotage\Http\Requests\Concerns\ValideChaineNonVide;

/**
 * API-L6 POST /pilotage/hypotheses/{id}/reviser — ferme ECART-L6-02
 * (decision utilisateur du 26/10/2026) : docs/api.md ne publiait aucune
 * route de creation de revision, alors que Pilotage\Services\
 * RevisionJeuHypotheses::reviser() (EF-P6.6) existait deja, teste, mais
 * jamais relie a une route HTTP.
 *
 * Corps { libelle? } et RIEN D'AUTRE : la revision copie INTEGRALEMENT
 * l'en-tete, les lignes, la repartition mensuelle et la repartition
 * commerciale du jeu source (RevisionJeuHypotheses::copier()) — seul le
 * libelle peut etre explicitement renomme a la creation ; tout le reste se
 * corrige APRES coup, sur le nouveau brouillon, via
 * PATCH /pilotage/hypotheses/{nouvel_id} (ECART-L6-01).
 */
class ReviserJeuHypothesesRequest extends FormRequest
{
    use ValideChaineNonVide;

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
            'libelle' => [
                'sometimes', 'nullable', 'string', 'max:120',
                $this->regleNonVideApresTrim('Le libelle ne peut pas etre une chaine vide.'),
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $champsInattendus = array_diff(array_keys($this->all()), ['libelle']);

            if ($champsInattendus !== []) {
                $validator->errors()->add(
                    'body',
                    'Cette operation n\'accepte que le champ libelle : '.implode(', ', $champsInattendus).' non attendu(s).'
                );
            }
        });
    }
}
