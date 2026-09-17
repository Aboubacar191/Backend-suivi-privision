<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;
use Modules\Suivi\Models\AffectationCompte;

/**
 * API-L3 POST /suivi/affectations/{id}/reaffecter, schema
 * ReaffectationAffectation — ADR-L3-05 points 3 et 4. objectif, echeance,
 * montant_potentiel, priorite et consignes NE SONT PAS ACCEPTES : le
 * service les RECOPIE de l'affectation sortante.
 *
 * commercial_id : « de la filiale de l'affectation, actif. » Resolue via
 * $this->route('id') (meme patron que EcriturePistePartielleRequest,
 * EcritureEquipePartielleRequest) : la ligne existe deja (verifiee sous
 * Global Scope, donc dans le perimetre) au moment ou la Policy autorise la
 * requete ; si elle n'existe pas, le controleur rendra 404 par ailleurs et
 * cette regle se contente alors de ne rien verifier (fail-open volontaire,
 * le 404 prime).
 */
class ReaffectationAffectationRequest extends FormRequest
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
            'commercial_id' => ['required', 'integer', 'min:1'],
            'transferer_pistes' => ['required', 'boolean'],
            'motif' => ['nullable', 'string', 'max:2000'],

            'objectif' => ['prohibited'],
            'echeance' => ['prohibited'],
            'montant_potentiel' => ['prohibited'],
            'priorite' => ['prohibited'],
            'consignes' => ['prohibited'],
            'filiale_id' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->filled('commercial_id') || $validator->errors()->has('commercial_id')) {
                return;
            }

            $affectation = AffectationCompte::query()->find($this->route('id'));

            if ($affectation === null) {
                return;
            }

            $existe = DB::table('core.utilisateur')
                ->where('id', $this->input('commercial_id'))
                ->where('actif', true)
                ->where('filiale_id', $affectation->filiale_id)
                ->exists();

            if (! $existe) {
                $validator->errors()->add('commercial_id', "Le commercial designe est introuvable, inactif ou hors filiale de l'affectation.");
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'commercial_id.required' => 'Le commercial entrant est obligatoire.',
            'transferer_pistes.required' => 'Le choix du transfert des pistes est obligatoire.',
        ];
    }
}
