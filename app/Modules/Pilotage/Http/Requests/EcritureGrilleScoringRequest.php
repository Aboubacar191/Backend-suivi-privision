<?php

namespace Modules\Pilotage\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Pilotage\Http\Requests\Concerns\ValideChaineNonVide;

/**
 * API-L5 POST /pilotage/baremes/scoring, schema EcritureGrilleScoring
 * (EF-P4.1, EF-P4.2, RG-P06). 'version', 'statut', 'date_effet',
 * 'score_min', 'filiale_id', 'auteur_id' NE SONT PAS ACCEPTES : score_min
 * est CALCULE, jamais saisi.
 *
 * RG-P06 (somme des maxima = 100) ET 'grille_degeneree' SONT DES CODES
 * METIER que le contrat rattache AUSSI au « service de creation »
 * (Pilotage\Services\VersionGrille). CE SERVICE, DEJA LIVRE (jamais
 * reecrit ici), NE VERIFIE PAS cette somme a la creation — seul
 * Pilotage\Services\ActivationGrille le fait, a l'activation. Cette
 * FormRequest ne reproduit donc PAS ce calcul (regle de gestion sans
 * producteur nomme = branche morte, ARB-L2-03) : un brouillon dont la somme
 * des maxima ne vaut pas 100 est ACCEPTE et sera refuse a l'activation.
 * ECART SIGNALE AU RAPPORT DE LIVRAISON.
 */
class EcritureGrilleScoringRequest extends FormRequest
{
    use ValideChaineNonVide;

    /** @var list<string> */
    private const SOURCES_PREREMPLISSAGE = ['couverture_decisionnelle', 'concurrence', 'porteur_interne'];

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
            'criteres' => ['required', 'array', 'min:1'],
            'criteres.*.libelle' => [
                'required', 'string', 'max:120',
                $this->regleNonVideApresTrim('Le libelle de chaque critere est obligatoire.'),
            ],
            'criteres.*.description' => ['nullable', 'string', 'max:2000'],
            'criteres.*.ordre' => ['required', 'integer', 'min:0', 'max:32767'],
            'criteres.*.source_preremplissage' => ['nullable', 'string', 'in:'.implode(',', self::SOURCES_PREREMPLISSAGE)],
            'criteres.*.options' => ['required', 'array', 'min:2'],
            'criteres.*.options.*.libelle' => [
                'required', 'string', 'max:120',
                $this->regleNonVideApresTrim('Le libelle de chaque option est obligatoire.'),
            ],
            'criteres.*.options.*.points' => ['required', 'integer', 'min:0', 'max:100'],
            'criteres.*.options.*.ordre' => ['required', 'integer', 'min:0', 'max:32767'],

            'version' => ['prohibited'],
            'statut' => ['prohibited'],
            'date_effet' => ['prohibited'],
            'score_min' => ['prohibited'],
            'filiale_id' => ['prohibited'],
            'auteur_id' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $criteres = (array) $this->input('criteres', []);

            $this->verifierUnique($validator, 'criteres', $criteres, 'ordre', 'Ordre de critere en double : chaque critere doit avoir un ordre unique dans la grille.');
            $this->verifierLibellesUniques($validator, 'criteres', $criteres, 'Le libelle de chaque critere doit etre unique dans la grille.');
            $this->verifierSourcePreremplissageUnique($validator, $criteres);

            foreach ($criteres as $index => $critere) {
                if (! is_array($critere)) {
                    continue;
                }

                $options = is_array($critere['options'] ?? null) ? $critere['options'] : [];

                $this->verifierUnique($validator, "criteres.{$index}.options", $options, 'ordre', "Ordre d'option en double sur le critere #{$index} : chaque option doit avoir un ordre unique dans son critere.");
                $this->verifierLibellesUniques($validator, "criteres.{$index}.options", $options, "Le libelle de chaque option doit etre unique dans son critere (critere #{$index}).");
            }
        });
    }

    /**
     * ADR-L5-06 — « au plus un critere par grille peut porter une source
     * donnee » : deux criteres 'couverture_decisionnelle' rendraient la
     * proposition ambigue.
     *
     * @param  list<mixed>  $criteres  contenu NON garanti par le type PHP :
     *                                 donnees brutes de la requete.
     */
    private function verifierSourcePreremplissageUnique(Validator $validator, array $criteres): void
    {
        $sources = [];

        foreach ($criteres as $critere) {
            $source = is_array($critere) ? ($critere['source_preremplissage'] ?? null) : null;

            if (is_string($source) && $source !== '') {
                $sources[] = $source;
            }
        }

        if (count($sources) !== count(array_unique($sources))) {
            $validator->errors()->add('criteres', 'Une meme source de preremplissage ne peut etre portee que par un seul critere de la grille.');
        }
    }

    /**
     * @param  list<mixed>  $elements  contenu NON garanti par le type PHP :
     *                                 donnees brutes de la requete.
     */
    private function verifierUnique(Validator $validator, string $champErreur, array $elements, string $cle, string $message): void
    {
        $valeurs = array_values(array_filter(array_map(
            static fn (mixed $element): mixed => is_array($element) ? ($element[$cle] ?? null) : null,
            $elements,
        ), static fn (mixed $valeur): bool => $valeur !== null));

        if (count($valeurs) !== count(array_unique($valeurs, SORT_REGULAR))) {
            $validator->errors()->add($champErreur, $message);
        }
    }

    /**
     * @param  list<mixed>  $elements  contenu NON garanti par le type PHP :
     *                                 donnees brutes de la requete.
     */
    private function verifierLibellesUniques(Validator $validator, string $champErreur, array $elements, string $message): void
    {
        $normalises = [];

        foreach ($elements as $element) {
            if (! is_array($element) || ! is_string($element['libelle'] ?? null)) {
                continue;
            }

            $normalises[] = mb_strtolower(trim((string) $element['libelle']));
        }

        if (count($normalises) !== count(array_unique($normalises))) {
            $validator->errors()->add($champErreur, $message);
        }
    }
}
