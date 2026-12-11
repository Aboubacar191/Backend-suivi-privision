<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /filiales/{id}/modele-devis — mission dev-backend (ecran 95
 * « Modele de devis »), ETENDUE SPEC-DEVIS-2026-0001 (2026-10-09, sept
 * nouveaux reglages de personnalisation fine du PDF). Les champs NULLABLE
 * (entete, pied, mentions_legales, couleur_principale, intitule_document,
 * cles_conditions_commerciales, libelles_colonnes) sont TOUS optionnels et
 * peuvent etre explicitement effaces par le client :
 * 'sometimes|nullable|...' sur chacun, SANS regle « au moins un requis » —
 * un corps vide est un no-op valide (upsert qui ne change rien), pas une
 * 422.
 *
 * LES TROIS BOOLEENS (afficher_sous_totaux_sections, afficher_montant_lettres,
 * afficher_signature_commercial) SONT OPTIONNELS MAIS **NON NULLABLES** :
 * la colonne est NOT NULL en base (defaut true) — omettre le champ ne le
 * touche pas, mais l'envoyer explicitement a null est refuse (422 de forme),
 * exactement comme la contrainte de la colonne l'exige.
 *
 * libelles_colonnes : LISTE FERMEE DE CLES, 'array:designation,quantite,
 * prix_unitaire,remise,tva,total_ht' — Laravel rejette toute cle hors cette
 * liste (ValidatesAttributes::validateArray, empty(array_diff_key(...))).
 * Une regle 'array' nue laisserait passer n'importe quelle cle : ce serait
 * une liste noire implicite, jamais acceptable pour une sortie (ici une
 * entree, mais le meme principe de prudence s'applique).
 *
 * cles_conditions_commerciales : chaque element suit EXACTEMENT le format de
 * suivi_texte_type.cle (Modules\Suivi\Http\Requests\EcritureTexteTypeRequest)
 * — '^[a-z0-9_]+$', 60 caracteres maximum.
 *
 * filiale_id, logo_path, cachet_path, created_by, updated_by, id :
 * PROHIBITED — logo_path et cachet_path ne s'ecrivent JAMAIS par ce chemin
 * (voir POST .../modele-devis/logo et .../cachet), et filiale_id est le
 * parametre de route, jamais un champ du corps.
 */
class EcritureModeleDevisRequest extends FormRequest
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
            'entete' => ['sometimes', 'nullable', 'string'],
            'pied' => ['sometimes', 'nullable', 'string'],
            'mentions_legales' => ['sometimes', 'nullable', 'string'],

            'couleur_principale' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'intitule_document' => ['sometimes', 'nullable', 'string', 'max:60'],

            'cles_conditions_commerciales' => ['sometimes', 'nullable', 'array'],
            'cles_conditions_commerciales.*' => ['string', 'max:60', 'regex:/^[a-z0-9_]+$/'],

            'libelles_colonnes' => [
                'sometimes',
                'nullable',
                'array:designation,quantite,prix_unitaire,remise,tva,total_ht',
            ],
            'libelles_colonnes.designation' => ['sometimes', 'nullable', 'string', 'max:40'],
            'libelles_colonnes.quantite' => ['sometimes', 'nullable', 'string', 'max:40'],
            'libelles_colonnes.prix_unitaire' => ['sometimes', 'nullable', 'string', 'max:40'],
            'libelles_colonnes.remise' => ['sometimes', 'nullable', 'string', 'max:40'],
            'libelles_colonnes.tva' => ['sometimes', 'nullable', 'string', 'max:40'],
            'libelles_colonnes.total_ht' => ['sometimes', 'nullable', 'string', 'max:40'],

            'afficher_sous_totaux_sections' => ['sometimes', 'boolean'],
            'afficher_montant_lettres' => ['sometimes', 'boolean'],
            'afficher_signature_commercial' => ['sometimes', 'boolean'],

            'filiale_id' => ['prohibited'],
            'logo_path' => ['prohibited'],
            'cachet_path' => ['prohibited'],
            'created_by' => ['prohibited'],
            'updated_by' => ['prohibited'],
            'id' => ['prohibited'],
        ];
    }
}
