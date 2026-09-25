<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Suivi\Http\Requests\Concerns\ReglesEcritureLigneDevis;
use Modules\Suivi\Models\Article;

/**
 * API-L4 PUT /suivi/devis/{id}/lignes, schema EcritureLignesDevis —
 * REMPLACEMENT D'ENSEMBLE : ce que le client envoie EST le devis apres
 * l'appel. RG-34 : total_ht (par ligne) et les cinq totaux de l'en-tete NE
 * SONT PAS DECLARES ICI — ils n'existent pas pour le serveur, une valeur
 * envoyee est IGNOREE EN SILENCE, jamais rejetee (aucune regle 'prohibited'
 * ne porte sur les champs de totaux de l'en-tete, a dessein).
 *
 * RG-30 : quand article_id est fourni et que designation, prix_unitaire_ht
 * ou taux_tva sont ABSENTS, Modules\Suivi\Services\LigneDevis les copie du
 * catalogue. Quand article_id est absent (ligne LIBRE, EF-11.2), les trois
 * deviennent OBLIGATOIRES ICI (withValidator) — aucune source ou les
 * copier.
 *
 * AUCUN CODE D'ERREUR POUR « remise trop elevee » NI « prix sous le
 * plancher » (API-L4) : ce ne sont pas des erreurs de forme, ce sont les
 * declencheurs normaux de RG-31 (soumission, mission separee).
 */
class EcritureLignesDevisRequest extends FormRequest
{
    use ReglesEcritureLigneDevis;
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
            'lignes' => ['present', 'array', 'max:200'],
            'lignes.*' => ['array'],

            'lignes.*.article_id' => ['nullable', 'integer', 'min:1', $this->regleExisteDansLePerimetre(Article::class)],
            'lignes.*.section' => ['nullable', 'string', 'max:80'],
            'lignes.*.designation' => ['nullable', 'string', 'min:1', 'max:180'],
            'lignes.*.quantite' => ['required', $this->regleQuantiteValide()],
            'lignes.*.prix_unitaire_ht' => ['nullable', 'integer', 'min:0'],
            'lignes.*.remise_pct' => ['nullable', $this->regleTauxValide()],
            'lignes.*.taux_tva' => ['nullable', $this->regleTauxValide()],
            'lignes.*.ordre' => ['nullable', 'integer', 'min:0', 'max:32767'],

            // Champs DERIVES/RECALCULES, jamais acceptes (API-L4, 422 de forme).
            'lignes.*.total_ht' => ['prohibited'],
            'lignes.*.id' => ['prohibited'],
            'lignes.*.devis_id' => ['prohibited'],
            'lignes.*.filiale_id' => ['prohibited'],
            'lignes.*.created_by' => ['prohibited'],
            'lignes.*.updated_by' => ['prohibited'],

            'remise_globale' => ['sometimes', $this->regleTauxValide()],
        ];
    }

    /**
     * RG-30, EF-11.2 — designation, prix_unitaire_ht et taux_tva sont
     * OBLIGATOIRES sur une ligne LIBRE (article_id absent ou null) : faute
     * de source d'ou les copier. Ecrit en apres-coup plutot qu'en regles
     * required_if/required_without a wildcards imbriques, pour rester
     * lisible et testable sans dependre d'un comportement Laravel implicite
     * sur les index de tableaux freres.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $lignes = $this->input('lignes');

            if (! is_array($lignes)) {
                return;
            }

            foreach ($lignes as $index => $ligne) {
                if (is_array($ligne)) {
                    $this->verifierLigneLibre($validator, $ligne, $index);
                }
            }
        });
    }

    /**
     * Extrait de withValidator() : sur une ligne LIBRE (article_id absent
     * ou null), designation, prix_unitaire_ht et taux_tva deviennent
     * obligatoires faute de source ou les copier (RG-30, EF-11.2). Isole
     * pour rester sous les seuils de complexite (ARCHI-L0), comportement
     * inchange.
     *
     * @param  array<string, mixed>  $ligne
     */
    private function verifierLigneLibre(Validator $validator, array $ligne, int|string $index): void
    {
        $ligneLibre = ! array_key_exists('article_id', $ligne) || $ligne['article_id'] === null;

        if (! $ligneLibre) {
            return;
        }

        if (! isset($ligne['designation']) || $ligne['designation'] === '') {
            $validator->errors()->add("lignes.{$index}.designation", 'Obligatoire pour une ligne libre, hors catalogue (EF-11.2).');
        }

        if (! array_key_exists('prix_unitaire_ht', $ligne) || $ligne['prix_unitaire_ht'] === null) {
            $validator->errors()->add("lignes.{$index}.prix_unitaire_ht", 'Obligatoire pour une ligne libre, hors catalogue (EF-11.2).');
        }

        if (! isset($ligne['taux_tva']) || $ligne['taux_tva'] === '') {
            $validator->errors()->add("lignes.{$index}.taux_tva", 'Obligatoire pour une ligne libre, hors catalogue (EF-11.2).');
        }
    }
}
