<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Http\Requests\Concerns\ValideParticipantsActivite;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;

/**
 * API-L2 POST /activites, schema EcritureActivite — RG-10, CA-34, US-23.
 * date_heure JAMAIS dans le futur n'est PAS verifie ici : porte par
 * Modules\Core\Services\EnregistrementActivite (code date_activite_future),
 * PAS par une FormRequest — now() n'est pas immutable au moment ou une
 * FormRequest est construite non plus, la meme raison qui l'exclut d'un
 * CHECK de base (docblock du service).
 *
 * core.activite.tiers_id est NOT NULL (migration 2026_09_16_000047) : si
 * seul piste_id est fourni, tiers_id est DEDUIT de la piste par
 * passedValidation() ci-dessous, pour que le controleur ne fasse jamais
 * cette lecture lui-meme (CLAUDE.md § 2 — aucun calcul dans un controleur).
 */
class EcritureActiviteRequest extends FormRequest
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
            'piste_id' => ['nullable', 'required_without:tiers_id', 'integer', 'min:1', $this->regleExisteDansLePerimetre(Piste::class)],
            'tiers_id' => ['nullable', 'required_without:piste_id', 'integer', 'min:1', $this->regleExisteDansLePerimetre(Tiers::class)],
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
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->verifierRattachementCoherent($validator);
            $this->verifierParticipants($validator);
        });
    }

    private function verifierRattachementCoherent(Validator $validator): void
    {
        $pisteId = $this->input('piste_id');
        $tiersId = $this->input('tiers_id');

        if ($pisteId === null || $tiersId === null) {
            return;
        }

        $piste = Piste::query()->find($pisteId);

        if ($piste !== null && $piste->tiers_id !== (int) $tiersId) {
            $validator->errors()->add('tiers_id', 'piste_id et tiers_id doivent designer le meme tiers.');
        }
    }

    /**
     * ARCHI-L2 § modele_donnees « core.activite » — tiers_id NOT NULL :
     * derive de la piste quand seul piste_id est fourni, AVANT que le
     * controleur ou le service ne voient les donnees validees.
     */
    protected function passedValidation(): void
    {
        if ($this->filled('tiers_id') || ! $this->filled('piste_id')) {
            return;
        }

        $piste = Piste::query()->find($this->input('piste_id'));

        if ($piste !== null) {
            $this->merge(['tiers_id' => $piste->tiers_id]);
        }
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'piste_id.required_without' => 'Au moins une piste ou un tiers doit etre indique.',
            'tiers_id.required_without' => 'Au moins une piste ou un tiers doit etre indique.',
            'date_heure.required' => "La date et l'heure de l'activite sont obligatoires.",
            'objet.required' => "L'objet de l'activite est obligatoire.",
            'latitude.required_with' => 'La latitude est obligatoire des lors que la longitude est fournie.',
            'longitude.required_with' => 'La longitude est obligatoire des lors que la latitude est fournie.',
        ];
    }
}
