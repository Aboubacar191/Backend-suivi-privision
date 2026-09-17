<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Http\Requests\Concerns\ValideParticipantsActivite;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TypeActivite;

/**
 * API-L2 POST /activites/{id}/correctif, schema CorrectifActivite — RG-10,
 * RG-22, US-23. piste_id et tiers_id sont HERITES de l'activite d'origine
 * (Modules\Core\Services\EnregistrementActivite::corriger()) et donc REFUSES
 * ici : un correctif qui changerait d'affaire ne corrigerait plus rien.
 * AUCUN champ de motif : core.activite n'en porte pas de colonne
 * (docs/schema-donnees.md), ce contrat n'en invente pas.
 */
class CorrectifActiviteRequest extends FormRequest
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
            'type_activite_id' => ['nullable', 'integer', 'min:1', $this->regleExisteDansLePerimetre(TypeActivite::class)],
            'date_heure' => ['required', 'date'],
            'duree_minutes' => ['nullable', 'integer', 'min:1'],
            'objet' => ['required', 'string', 'min:2', 'max:200'],
            'compte_rendu' => ['nullable', 'string'],
            'latitude' => ['nullable', 'numeric', 'min:-90', 'max:90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'min:-180', 'max:180', 'required_with:latitude'],
            'participants' => ['sometimes', 'array'],
            'participants.*.contact_id' => ['nullable', 'integer', 'min:1', $this->regleExisteDansLePerimetre(Contact::class)],
            'participants.*.utilisateur_id' => ['nullable', 'integer', 'min:1', $this->regleExiste('core.utilisateur')],

            'piste_id' => ['prohibited'],
            'tiers_id' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->verifierParticipants($validator);
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'date_heure.required' => "La date et l'heure du correctif sont obligatoires.",
            'objet.required' => "L'objet du correctif est obligatoire.",
            'piste_id.prohibited' => "Le rattachement est herite de l'activite d'origine, il ne se saisit pas.",
            'tiers_id.prohibited' => "Le rattachement est herite de l'activite d'origine, il ne se saisit pas.",
        ];
    }
}
