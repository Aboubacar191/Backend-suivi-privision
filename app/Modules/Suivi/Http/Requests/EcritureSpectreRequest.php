<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Models\FonctionDecisionnelle;

/**
 * API-L3 PUT /suivi/tiers/{id}/spectre ET PUT /suivi/pistes/{id}/spectre,
 * MEME schema EcritureSpectre (« l'identite de forme n'est pas une identite
 * de donnees », API-L3) : UNE SEULE FormRequest pour les deux operations —
 * deux implementations de la meme validation divergeraient au premier
 * correctif (meme motif que RG-09 ecrite une seule fois dans
 * CouvertureDecisionnelle).
 *
 * ETAT FINAL, PAS UNE FUSION : { lignes: [] } vide le spectre et EST
 * LEGITIME. 'lignes' utilise donc la regle 'present' (le CORPS doit porter
 * la cle) et non 'required' — 'required' de Laravel rejette un TABLEAU VIDE
 * (count() < 1), ce qui interdirait a tort de vider un spectre.
 *
 * POIDS HORS BORNES (0..4, RG-07) N'EST PAS VERIFIE ICI : API-L3 est
 * EXPLICITE, poids_hors_bornes est jete PAR LE SERVICE
 * (Suivi\Services\SpectreTiers::validerLignes /
 * Suivi\Services\SpectrePiste::validerLignes) et publie AVEC code. Ajouter
 * ici une regle min:0/max:4 court-circuiterait la FormRequest AVANT le
 * service et rendrait ce code une BRANCHE MORTE — exactement le defaut deja
 * survenu trois fois sur ce projet (ARB-L2-03, ARB-L2-04, ARB-L3-01). Cette
 * FormRequest ne verifie donc que 'poids non entier' (regle de FORME).
 *
 * contact_hors_tiers (RG-25/RG-08) N'EST PAS VERIFIE ICI non plus, pour la
 * meme raison : jete par le service, AVEC code.
 */
class EcritureSpectreRequest extends FormRequest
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
            'lignes' => ['present', 'array', 'max:50'],
            'lignes.*' => ['array'],
            'lignes.*.fonction_decisionnelle_id' => ['required', 'integer', 'min:1', $this->regleExisteDansLePerimetre(FonctionDecisionnelle::class)],
            'lignes.*.contact_id' => ['nullable', 'integer', 'min:1'],
            'lignes.*.poids' => ['required', 'integer'],
        ];
    }

    /**
     * « Un meme contact ne peut apparaitre qu'une fois dans lignes » —
     * verifie ICI (avant la base) plutot que de laisser l'index unique
     * partiel (uq_spectre_decision_contact / uq_spectre_piste_contact)
     * produire une violation 23505 non traduite. Ignore les lignes SANS
     * contact_id (null AUTORISE plusieurs fois : « fonction connue,
     * personne inconnue » peut se repeter).
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            // Le contenu n'est PAS suppose deja conforme ici : les regles
            // 'lignes.*' => ['array'] peuvent avoir echoue sans empecher ce
            // callback after() de s'executer (Laravel evalue TOUTES les
            // regles avant d'agreger les erreurs) — is_array() ci-dessous
            // n'est donc pas redondant, une ligne malformee reste possible.
            /** @var list<mixed> $lignes */
            $lignes = (array) $this->input('lignes', []);
            $contactsVus = [];

            foreach ($lignes as $index => $ligne) {
                $contactId = is_array($ligne) ? ($ligne['contact_id'] ?? null) : null;

                if ($contactId === null) {
                    continue;
                }

                if (in_array($contactId, $contactsVus, true)) {
                    $validator->errors()->add(
                        "lignes.$index.contact_id",
                        'Un meme contact ne peut figurer qu\'une seule fois dans le spectre.'
                    );

                    continue;
                }

                $contactsVus[] = $contactId;
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lignes.present' => 'Le corps doit porter la cle lignes (un tableau vide est accepte).',
            'lignes.max' => 'Un spectre ne peut pas depasser 50 lignes.',
            'lignes.*.fonction_decisionnelle_id.required' => 'La fonction decisionnelle est obligatoire pour chaque ligne.',
            'lignes.*.fonction_decisionnelle_id.integer' => 'La fonction decisionnelle est invalide.',
            'lignes.*.poids.required' => 'Le poids est obligatoire pour chaque ligne.',
            'lignes.*.poids.integer' => 'Le poids doit etre un entier (RG-07).',
        ];
    }
}
