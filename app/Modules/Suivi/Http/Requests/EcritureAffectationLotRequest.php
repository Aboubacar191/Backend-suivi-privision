<?php

namespace Modules\Suivi\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Modules\Suivi\Http\Requests\Concerns\ValideChaineNonVide;

/**
 * API-L3 POST /suivi/affectations, schema EcritureAffectationLot — RG-27,
 * RG-28, ADR-L3-05. filiale_id, statut, cloture_at et motif_cloture NE SONT
 * PAS ACCEPTES : filiale_id est derive du tiers par
 * Modules\Suivi\Services\AffectationCompte::affecter, le statut initial est
 * toujours 'affectee'.
 *
 * tiers_id N'EST PAS VERIFIE ICI contre le perimetre (pas de
 * regleExisteDansLePerimetre) : API-L3 est EXPLICITE, « un tiers hors
 * perimetre est invisible (Global Scope) et rend 404 a la resolution,
 * jamais une affectation silencieuse dans une autre filiale » — la
 * verification vit dans Modules\Suivi\Services\AffectationCompte::
 * creerUneLigne (Tiers::query()->findOrFail), pas ici.
 *
 * commercial_id, lui, N'A AUCUN GARDIEN DANS LE SERVICE (AffectationCompte::
 * creerUneLigne l'utilise tel quel) : la regle « de la filiale des tiers,
 * actif » (API-L3) est donc portee ICI, en 422 de forme — seule la creation
 * en lot etant reservee a responsable_commercial/dg_filiale (roles
 * MONO-filiale, AffectationComptePolicy::create), la filiale de reference
 * est sans ambiguite celle de l'auteur de la requete.
 */
class EcritureAffectationLotRequest extends FormRequest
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
            'tiers_id' => ['required', 'array', 'min:1', 'max:100'],
            'tiers_id.*' => ['integer', 'min:1', 'distinct'],
            'commercial_id' => ['required', 'integer', 'min:1', $this->regleCommercialFilialeActif()],
            'objectif' => ['required', 'string', 'max:2000', $this->regleNonVideApresTrim("L'objectif est obligatoire (RG-28).")],
            'montant_potentiel' => ['nullable', 'integer', 'min:0'],
            'echeance' => ['required', 'date_format:Y-m-d'],
            'priorite' => ['sometimes', 'string', 'in:basse,normale,haute'],
            'consignes' => ['nullable', 'string', 'max:2000'],

            'filiale_id' => ['prohibited'],
            'statut' => ['prohibited'],
            'cloture_at' => ['prohibited'],
            'motif_cloture' => ['prohibited'],
        ];
    }

    /**
     * API-L3 EcritureAffectationLot.commercial_id : « Commercial ENTRANT, de
     * la filiale des tiers, actif. Hors filiale ou desactive : 422, jamais
     * 403. »
     */
    private function regleCommercialFilialeActif(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $filialeId = $this->user()?->filiale_id;

            $existe = $filialeId !== null && DB::table('core_utilisateur')
                ->where('id', $value)
                ->where('actif', true)
                ->where('filiale_id', $filialeId)
                ->exists();

            if (! $existe) {
                $fail('Le commercial designe est introuvable, inactif ou hors filiale.');
            }
        };
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'tiers_id.required' => 'Au moins un tiers doit etre affecte.',
            'tiers_id.min' => 'Au moins un tiers doit etre affecte.',
            'tiers_id.*.distinct' => 'Un meme tiers ne peut pas figurer deux fois dans le lot.',
            'commercial_id.required' => 'Le commercial entrant est obligatoire.',
            'echeance.required' => "L'echeance est obligatoire (RG-28).",
        ];
    }
}
