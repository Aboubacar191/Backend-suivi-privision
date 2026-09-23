<?php

namespace Modules\Pilotage\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Services\CalculCascade;

/**
 * API-L6 POST /pilotage/cascade/simuler, schema EcritureSimulationCascade
 * (EF-P7.9, ARB-L6-07). NE CONTIENT QUE CE DONT LES SIX FORMULES DE
 * docs/calculs.md § 4 DEPENDENT : aucun jeu_id, aucun libelle, aucune date,
 * aucun scenario, aucun mensuel ni commerciaux — REFUSES en 422 DE FORME
 * plutot qu'acceptes et ignores.
 *
 * LA SOMME DES PARTS EST VERIFIEE ICI, DONC EN 422 DE FORME ET SANS CODE
 * (ARB-L6-07) : aucun service metier n'est traverse par cette operation,
 * publier un code que personne ne jette ferait ecrire une branche morte.
 */
class SimulerCascadeRequest extends FormRequest
{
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
            'objectif_ca' => ['required', 'integer', 'min:1'],
            'taux_closing' => ['required', 'string', 'regex:/^[01]\.[0-9]{4}$/', $this->regleTauxStrict()],
            'taux_piste_offre' => ['required', 'string', 'regex:/^[01]\.[0-9]{4}$/', $this->regleTauxStrict()],
            'rdv_moyens_par_offre' => ['required', 'string', 'regex:/^[0-9]{1,3}\.[0-9]$/', $this->regleRdvStrictementPositif()],

            'lignes' => ['required', 'array', 'min:1'],
            'lignes.*.ligne_offre_id' => [
                'required', 'integer', 'min:1',
                $this->regleExisteDansLePerimetre(LigneOffre::class),
            ],
            'lignes.*.part' => ['required', 'string', 'regex:/^[01]\.[0-9]{4}$/', $this->reglePartStricte()],
            'lignes.*.ticket_moyen' => ['required', 'integer', 'min:1'],

            'jeu_id' => ['prohibited'],
            'libelle' => ['prohibited'],
            'date_debut' => ['prohibited'],
            'date_fin' => ['prohibited'],
            'scenario' => ['prohibited'],
            'mensuel' => ['prohibited'],
            'commerciaux' => ['prohibited'],
            'statut' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $lignes = (array) $this->input('lignes', []);

            $ligneOffreIds = array_values(array_filter(array_map(
                static fn (mixed $ligne): mixed => is_array($ligne) ? ($ligne['ligne_offre_id'] ?? null) : null,
                $lignes,
            ), static fn (mixed $id): bool => $id !== null));

            if (count($ligneOffreIds) !== count(array_unique($ligneOffreIds))) {
                $validator->errors()->add('lignes', 'Une meme ligne d\'offre ne peut figurer deux fois dans la simulation.');
            }

            $this->verifierSommeDesParts($validator, $lignes);
        });
    }

    /**
     * ARB-L6-07 — la somme des parts doit valoir EXACTEMENT 10000
     * dix-milliemes, en entiers, jamais en flottants (ADR-L6-01).
     *
     * @param  array<int, mixed>  $lignes
     */
    private function verifierSommeDesParts(Validator $validator, array $lignes): void
    {
        $somme = 0;
        $toutesValides = true;

        foreach ($lignes as $ligne) {
            $part = is_array($ligne) ? ($ligne['part'] ?? null) : null;

            if (! is_string($part) || preg_match('/^[01]\.[0-9]{4}$/', $part) !== 1) {
                $toutesValides = false;

                continue;
            }

            $somme += CalculCascade::enDixMilliemes($part);
        }

        if ($toutesValides && $lignes !== [] && $somme !== 10000) {
            $validator->errors()->add('lignes', "La somme des parts des lignes vaut {$somme} dix-milliemes, 10000 attendu.");
        }
    }

    private function regleTauxStrict(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || preg_match('/^[01]\.[0-9]{4}$/', $value) !== 1) {
                return;
            }

            $e4 = CalculCascade::enDixMilliemes($value);

            if ($e4 <= 0 || $e4 >= 10000) {
                $fail('Le taux doit etre strictement compris entre 0 et 1.');
            }
        };
    }

    private function reglePartStricte(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || preg_match('/^[01]\.[0-9]{4}$/', $value) !== 1) {
                return;
            }

            $e4 = CalculCascade::enDixMilliemes($value);

            if ($e4 <= 0 || $e4 > 10000) {
                $fail('La part doit etre strictement superieure a 0 et au plus egale a 1.');
            }
        };
    }

    private function regleRdvStrictementPositif(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || preg_match('/^[0-9]{1,3}\.[0-9]$/', $value) !== 1) {
                return;
            }

            if (CalculCascade::enDixiemes($value) <= 0) {
                $fail('Le nombre moyen de rendez-vous par offre doit etre strictement positif.');
            }
        };
    }
}
