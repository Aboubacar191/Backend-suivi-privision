<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Http\Requests\Concerns\ValideParticipantsActivite;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TypeActivite;

/**
 * API-L2 PATCH /activites/{id}, schema EcritureActivitePartielle — RG-10,
 * CA-34. Modification DIRECTE, autorisee uniquement DANS LE DELAI parametre
 * par filiale : Modules\Core\Services\EnregistrementActivite::modifier()
 * refuse (403 activite_hors_delai_modification) au-dela, cette FormRequest
 * ne porte que la FORME. piste_id, tiers_id et correctif_de_id ne sont PAS
 * modifiables : rattacher apres coup une trace a une autre affaire est une
 * reecriture de l'histoire.
 */
class EcritureActivitePartielleRequest extends FormRequest
{
    use ValideExistenceDeTable;
    use ValideParticipantsActivite;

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
            // AMBIGUITE CONTRAT/SCHEMA SIGNALEE (rapport de livraison L2c,
            // voir Modules\Core\Http\Requests\EcritureActiviteRequest) :
            // core.activite.type_activite_id est NOT NULL en base ; 'sometimes'
            // sans 'nullable' refuse une valeur null explicite en 422 plutot
            // que de laisser passer un 500 sur violation de contrainte.
            'type_activite_id' => ['sometimes', 'integer', 'min:1', $this->regleExisteDansLePerimetre(TypeActivite::class)],
            'date_heure' => ['sometimes', 'date'],
            'duree_minutes' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'objet' => ['sometimes', 'string', 'min:2', 'max:200'],
            'compte_rendu' => ['sometimes', 'nullable', 'string'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'min:-90', 'max:90', 'required_with:longitude'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'min:-180', 'max:180', 'required_with:latitude'],
            'participants' => ['sometimes', 'array'],
            'participants.*.contact_id' => ['nullable', 'integer', 'min:1', $this->regleExisteDansLePerimetre(Contact::class)],
            'participants.*.utilisateur_id' => ['nullable', 'integer', 'min:1', $this->regleExiste('core.utilisateur')],

            'piste_id' => ['prohibited'],
            'tiers_id' => ['prohibited'],
            'correctif_de_id' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->all() === []) {
                $validator->errors()->add('_', 'Au moins un champ doit etre fourni.');
            }

            $this->verifierParticipants($validator);
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'piste_id.prohibited' => 'Le rattachement ne se modifie pas par ce chemin.',
            'tiers_id.prohibited' => 'Le rattachement ne se modifie pas par ce chemin.',
            'correctif_de_id.prohibited' => "La chaine de correctif n'est pas modifiable.",
        ];
    }
}
