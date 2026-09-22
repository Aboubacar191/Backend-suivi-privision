<?php

namespace Modules\Pilotage\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Pilotage\Http\Requests\Concerns\ValideChaineNonVide;
use Modules\Pilotage\Services\CalculProbabilite;

/**
 * API-L5 POST /pilotage/baremes/entree, schema EcritureBaremeEntree
 * (EF-P3.1, EF-P3.2, EF-P3.3). 'version', 'statut', 'date_effet',
 * 'filiale_id', 'auteur_id' NE SONT PAS ACCEPTES.
 *
 * BORNES (regle 1 d'EF-P3.2) VERIFIEES ICI, EN FORME, SANS CODE : chaque
 * probabilite dans [0.0100 ; 0.9900], au format CHAINE A QUATRE DECIMALES
 * EXACTEMENT — un nombre JSON est refuse comme tel par la regle 'string'.
 *
 * Les regles 2 (sans_concurrence >= avec_concurrence) et 3 (croissance par
 * rang) sont des contraintes MULTI-LIGNES que le contrat rattache a un code
 * metier 'bareme_incoherent' « jete par Pilotage\Services\VersionBareme ».
 * CE SERVICE, DEJA LIVRE (jamais reecrit dans cette mission), NE VERIFIE PAS
 * ces deux regles a la creation — seul Pilotage\Services\ActivationBareme le
 * fait, et seulement a l'ACTIVATION. Cette FormRequest NE REPRODUIT PAS ces
 * regles (une regle de gestion inventee ici, sans producteur nomme, serait
 * une branche morte au sens d'ARB-L2-03) : un brouillon incoherent EST
 * ACCEPTE et sera refuse a l'activation, ou son incoherence n'a plus a etre
 * devinee. ECART SIGNALE AU RAPPORT DE LIVRAISON, PAS CORRIGE ICI (aucun
 * Service n'est reecrit dans cette mission).
 */
class EcritureBaremeEntreeRequest extends FormRequest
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
            'etapes' => ['required', 'array', 'min:2'],
            'etapes.*.rang' => ['required', 'integer', 'min:1', 'max:32767'],
            'etapes.*.libelle' => [
                'required', 'string', 'max:120',
                $this->regleNonVideApresTrim('Le libelle de chaque etape est obligatoire.'),
            ],
            'etapes.*.proba_avec_concurrence' => [
                'required', 'string', 'regex:/^0\.[0-9]{4}$/',
                $this->regleDansLesBornes(),
            ],
            'etapes.*.proba_sans_concurrence' => [
                'required', 'string', 'regex:/^0\.[0-9]{4}$/',
                $this->regleDansLesBornes(),
            ],

            'version' => ['prohibited'],
            'statut' => ['prohibited'],
            'date_effet' => ['prohibited'],
            'filiale_id' => ['prohibited'],
            'auteur_id' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $etapes = (array) $this->input('etapes', []);

            $this->verifierRangsConsecutifs($validator, $etapes);
            $this->verifierLibellesUniques($validator, $etapes);
        });
    }

    /**
     * EF-P3.2 — bornes [0.0100 ; 0.9900]. Comparaison en DIX-MILLIEMES
     * (Pilotage\Services\CalculProbabilite::enDixMilliemes, deja livree,
     * UNIQUE conversion chaine -> entier du module — appelee, jamais
     * reecrite) : aucun flottant n'intervient dans cette regle de forme.
     */
    private function regleDansLesBornes(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (! is_string($value) || preg_match('/^0\.[0-9]{4}$/', $value) !== 1) {
                return;
            }

            $e4 = CalculProbabilite::enDixMilliemes($value);

            if ($e4 < 100 || $e4 > 9900) {
                $fail('La probabilite doit etre comprise entre 0.0100 et 0.9900 (EF-P3.2).');
            }
        };
    }

    /**
     * EF-P3.2 — « les rangs doivent former une suite d'entiers CONSECUTIFS a
     * partir de 1 » : un trou rendrait « la derniere etape », d'ou est copie
     * le plafond, dependante de l'ordre de lecture.
     *
     * @param  list<mixed>  $etapes  contenu NON garanti par le type PHP : donnees
     *                               brutes de la requete, is_array() reste un
     *                               controle reel a l'execution.
     */
    private function verifierRangsConsecutifs(Validator $validator, array $etapes): void
    {
        $rangs = array_values(array_filter(array_map(
            static fn (mixed $etape): mixed => is_array($etape) ? ($etape['rang'] ?? null) : null,
            $etapes,
        ), static fn (mixed $rang): bool => is_int($rang)));

        sort($rangs);

        $attendus = range(1, count($etapes));

        if ($rangs !== $attendus) {
            $validator->errors()->add('etapes', 'Les rangs des etapes doivent former une suite consecutive a partir de 1, sans doublon.');
        }
    }

    /**
     * EF-P3.2 — libelle « unique dans le bareme, insensible a la casse et
     * aux espaces de bord ».
     *
     * @param  list<mixed>  $etapes  contenu NON garanti par le type PHP : donnees
     *                               brutes de la requete, is_array() reste un
     *                               controle reel a l'execution.
     */
    private function verifierLibellesUniques(Validator $validator, array $etapes): void
    {
        $normalises = [];

        foreach ($etapes as $etape) {
            if (! is_array($etape) || ! is_string($etape['libelle'] ?? null)) {
                continue;
            }

            $normalises[] = mb_strtolower(trim((string) $etape['libelle']));
        }

        if (count($normalises) !== count(array_unique($normalises))) {
            $validator->errors()->add('etapes', 'Le libelle de chaque etape doit etre unique dans le bareme.');
        }
    }
}
