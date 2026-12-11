<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * POST /referentiels/textes-types — creation d'un suivi_texte_type (mission
 * dev-backend, ecran 96 « Textes types »). PAS un referentiel standard
 * (ReferentielControllerAbstrait ne convient pas : pas de colonne 'actif'
 * ni 'ordre') : FormRequest dediee.
 *
 * cle : format ^[a-z0-9_]+$, maxLength 60 (meme CHECK que la migration,
 * chk_texte_type_cle_format et longueur de colonne — AUCUNE borne
 * inventee au-dela). contenu : chaine NON VIDE APRES TRIM (meme CHECK que
 * chk_texte_type_contenu_non_vide, anticipee en 422 avant que la base ait
 * a la refuser en 500 non exploitable, meme patron que
 * Modules\Suivi\Http\Requests\Concerns\ValideChaineNonVide ailleurs dans
 * ce module).
 *
 * filiale_id, created_by, updated_by, id : PROHIBITED — filiale_id est
 * DERIVE DU CONTEXTE par Modules\Core\Models\Concerns\AppartientAFiliale
 * (creating()), jamais accepte en entree (meme regle que
 * EcritureArticleRequest).
 *
 * UNICITE DE (filiale_id, cle) — DEUX CHEMINS, meme convention que
 * suivi_article (reference) : le cas CONCURRENT est le 409 traduit par
 * Modules\Core\Http\Controllers\Concerns\TraduitConflitsBaseDeDonnees dans
 * le controleur, cette FormRequest ne verifie PAS l'unicite elle-meme (une
 * regle Laravel 'unique' interrogerait la table HORS Global Scope de
 * filiale, ce qui est exactement ce que le 409 applicatif evite de
 * dupliquer).
 */
class EcritureTexteTypeRequest extends FormRequest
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
            'cle' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/'],
            'contenu' => ['required', 'string'],

            'filiale_id' => ['prohibited'],
            'created_by' => ['prohibited'],
            'updated_by' => ['prohibited'],
            'id' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $contenu = $this->input('contenu');

            if (is_string($contenu) && trim($contenu) === '') {
                $validator->errors()->add('contenu', 'Le contenu ne peut pas etre vide.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'cle.regex' => "La cle ne peut contenir que des minuscules, chiffres et underscores (ex. 'conditions_paiement').",
        ];
    }
}
