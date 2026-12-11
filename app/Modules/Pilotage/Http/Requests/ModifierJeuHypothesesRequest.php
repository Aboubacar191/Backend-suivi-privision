<?php

namespace Modules\Pilotage\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Pilotage\Http\Requests\Concerns\ValideChaineNonVide;
use Modules\Pilotage\Models\LigneOffre;

/**
 * API-L6 PATCH /pilotage/hypotheses/{id} — ferme ECART-L6-01 (« aucune
 * route de modification n'est publiee », absence a dessein de docs/api.md
 * au moment du lot L6, decision utilisateur du 25/10/2026 de la refermer).
 * MEME FORME que Pilotage\Http\Requests\CreerJeuHypothesesRequest,
 * dupliquee a dessein plutot que partagee : deux operations independantes,
 * deux cycles de vie de validation independants (ARCHI-L6 conventions.
 * gestion_erreurs, meme motif que les Requests de L5).
 *
 * AGREGAT COMPLET, COMME A LA CREATION : lignes[] et mensuel[] sont
 * obligatoires, commerciaux[] facultatif. Le controle 'brouillon
 * uniquement' n'est PAS ici (ce serait un controle sur une ressource, pas
 * sur une forme) : il est jete par Pilotage\Services\
 * AgregatJeuHypotheses::modifier(), code 'jeu_fige', FILET pose EN BASE
 * par le trigger trg_jeu_hypotheses_gel (famille 1, ADR-L6-05).
 */
class ModifierJeuHypothesesRequest extends FormRequest
{
    use ValideChaineNonVide;
    use ValideExistenceDeTable;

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
                'required', 'string', 'max:120',
                $this->regleNonVideApresTrim('Le libelle est obligatoire.'),
            ],
            'date_debut' => ['required', 'date_format:Y-m-d'],
            'date_fin' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_debut'],
            'objectif_ca' => ['required', 'integer', 'min:1'],
            'taux_closing' => ['required', 'string', 'regex:/^[01]\.[0-9]{4}$/', $this->regleTauxStrict()],
            'taux_piste_offre' => ['required', 'string', 'regex:/^[01]\.[0-9]{4}$/', $this->regleTauxStrict()],
            'rdv_moyens_par_offre' => ['required', 'string', 'regex:/^[0-9]{1,3}\.[0-9]$/', $this->regleRdvStrictementPositif()],
            'scenario' => ['sometimes', 'string', 'in:prudent,median,offensif'],

            'lignes' => ['required', 'array', 'min:1'],
            'lignes.*.ligne_offre_id' => [
                'required', 'integer', 'min:1',
                $this->regleExisteDansLePerimetre(LigneOffre::class),
            ],
            'lignes.*.part' => ['required', 'string', 'regex:/^[01]\.[0-9]{4}$/', $this->reglePartStricte()],
            'lignes.*.ticket_moyen' => ['required', 'integer', 'min:1'],

            'mensuel' => ['required', 'array', 'min:1', 'max:24'],
            'mensuel.*.mois' => ['required', 'date_format:Y-m-d', 'regex:/^\d{4}-\d{2}-01$/'],
            'mensuel.*.poids' => ['required', 'string', 'regex:/^[01]\.[0-9]{4}$/'],

            'commerciaux' => ['sometimes', 'array'],
            'commerciaux.*.utilisateur_id' => [
                'required', 'integer', 'min:1',
                $this->regleExiste('core_utilisateur'),
            ],
            'commerciaux.*.part' => ['required', 'string', 'regex:/^[01]\.[0-9]{4}$/', $this->reglePartStricte()],

            'statut' => ['prohibited'],
            'valide_par' => ['prohibited'],
            'valide_at' => ['prohibited'],
            'commentaire' => ['prohibited'],
            'filiale_id' => ['prohibited'],
            'revision_de_id' => ['prohibited'],
            'created_by' => ['prohibited'],
            'updated_by' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->refuserLesDoublons($validator, 'lignes', 'ligne_offre_id', 'Une meme ligne d\'offre ne peut figurer deux fois dans le jeu.');
            $this->refuserLesDoublons($validator, 'commerciaux', 'utilisateur_id', 'Un meme commercial ne peut figurer deux fois dans la repartition.');
        });
    }

    private function refuserLesDoublons(Validator $validator, string $champ, string $sousChamp, string $message): void
    {
        $elements = (array) $this->input($champ, []);

        $valeurs = array_values(array_filter(array_map(
            static fn (mixed $element): mixed => is_array($element) ? ($element[$sousChamp] ?? null) : null,
            $elements,
        ), static fn (mixed $valeur): bool => $valeur !== null));

        if (count($valeurs) !== count(array_unique($valeurs))) {
            $validator->errors()->add($champ, $message);
        }
    }

    private function regleTauxStrict(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (! is_string($value) || preg_match('/^[01]\.[0-9]{4}$/', $value) !== 1) {
                return;
            }

            $e4 = ((int) explode('.', $value)[0]) * 10000 + (int) explode('.', $value)[1];

            if ($e4 <= 0 || $e4 >= 10000) {
                $fail('Le taux doit etre strictement compris entre 0 et 1.');
            }
        };
    }

    private function reglePartStricte(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (! is_string($value) || preg_match('/^[01]\.[0-9]{4}$/', $value) !== 1) {
                return;
            }

            $e4 = ((int) explode('.', $value)[0]) * 10000 + (int) explode('.', $value)[1];

            if ($e4 <= 0 || $e4 > 10000) {
                $fail('La part doit etre strictement superieure a 0 et au plus egale a 1.');
            }
        };
    }

    private function regleRdvStrictementPositif(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (! is_string($value) || preg_match('/^[0-9]{1,3}\.[0-9]$/', $value) !== 1) {
                return;
            }

            [$entier, $fraction] = explode('.', $value);

            if (((int) $entier) * 10 + (int) $fraction <= 0) {
                $fail('Le nombre moyen de rendez-vous par offre doit etre strictement positif.');
            }
        };
    }
}
