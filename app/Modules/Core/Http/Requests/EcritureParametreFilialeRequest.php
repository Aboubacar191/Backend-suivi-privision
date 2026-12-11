<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * PATCH /filiales/{id}/parametres — écriture des treize clés de
 * core_parametre_filiale (docs/schema-donnees.md lignes 148-164).
 *
 * EXTENSION (mission dev-backend, écrans 95/96/97 « Parametrage ») : le
 * périmètre était jusque-là restreint à quatre clés de module 'pilotage' ;
 * il couvre désormais la liste blanche complète, les treize clés restant
 * TOUTES facultatives (« sometimes ») et AU MOINS UNE requise (422 DE FORME
 * sinon, voir withValidator()).
 *
 * Les règles miment EXACTEMENT les CHECK PostgreSQL de la table (type
 * 'entier'/'montant' -> `^[0-9]+$`, type 'decimal' -> `^[0-9]+(\.[0-9]{1,4})?$`,
 * type 'booleen' -> règle Laravel 'boolean') : aucune borne supplémentaire
 * inventée (ex. un plafond de pourcentage ou de montant) n'est ajoutée
 * au-delà de ce que le schéma documente déjà — en particulier pour les deux
 * seuils de validation de devis (RG-31), qui n'ont NI défaut NI plafond
 * documentés : seule la forme (montant entier positif) est vérifiée ici.
 */
class EcritureParametreFilialeRequest extends FormRequest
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
            'delai_modification_activite_heures' => ['sometimes', 'integer', 'min:0'],
            'delai_piste_dormante_jours' => ['sometimes', 'integer', 'min:0'],
            'delai_relance_avant_echeance_jours' => ['sometimes', 'integer', 'min:0'],
            'delai_client_ancien_mois' => ['sometimes', 'integer', 'min:0'],
            'validation_conversion_active' => ['sometimes', 'boolean'],
            'delai_compte_non_travaille_jours' => ['sometimes', 'integer', 'min:0'],
            'seuil_validation_devis_niveau_1' => ['sometimes', 'integer', 'min:0'],
            'seuil_validation_devis_niveau_2' => ['sometimes', 'integer', 'min:0'],
            'lignes_libres_autorisees' => ['sometimes', 'boolean'],
            'delai_score_perime_jours' => ['sometimes', 'integer', 'min:0'],
            'duree_comptabilisation_mois' => ['sometimes', 'integer', 'min:0'],
            'seuil_ecart_hypothese_pct' => ['sometimes', 'regex:/^[0-9]+(\.[0-9]{1,4})?$/'],
            'seuil_ecart_alerte_pct' => ['sometimes', 'regex:/^[0-9]+(\.[0-9]{1,4})?$/'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->all() === []) {
                $validator->errors()->add('_', 'Au moins un paramètre doit être fourni.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'seuil_ecart_hypothese_pct.regex' => 'Le seuil doit être un nombre positif, au plus quatre décimales (ex. 10 ou 7.5).',
            'seuil_ecart_alerte_pct.regex' => 'Le seuil doit être un nombre positif, au plus quatre décimales (ex. 10 ou 7.5).',
        ];
    }
}
