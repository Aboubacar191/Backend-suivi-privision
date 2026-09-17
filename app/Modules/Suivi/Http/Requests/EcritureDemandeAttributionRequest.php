<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Models\Tiers;
use Modules\Suivi\Http\Requests\Concerns\ValideChaineNonVide;

/**
 * API-L3 POST /suivi/demandes-attribution, schema EcritureDemandeAttribution
 * — EF-5.7, RG-29. statut, decideur_id, decide_at, motif_decision et
 * filiale_id NE SONT PAS ACCEPTES.
 *
 * AMBIGUITE DE CONTRAT SIGNALEE (a trancher par le tech-lead) : la
 * description du champ tiers_id dit « Hors perimetre : 404 (le Global Scope
 * le rend invisible), jamais 403 », mais l'enumeration LOCALE de la reponse
 * 422 de CETTE operation liste explicitement « tiers_id absent ou hors
 * perimetre » parmi les refus DE FORME. Choix fait ICI, en faveur du texte
 * le plus specifique (l'enumeration 422 de l'operation elle-meme) :
 * regleExisteDansLePerimetre() ci-dessous, qui rend 422 SANS code sur un
 * tiers absent ou hors perimetre — PAS un 404 via findOrFail cote service.
 * A l'inverse, POST /suivi/affectations (EcritureAffectationLotRequest) NE
 * verifie PAS l'existence de tiers_id : sa prose et son enumeration 422
 * s'accordent, elles, sur un 404 rendu par le service.
 */
class EcritureDemandeAttributionRequest extends FormRequest
{
    use ValideChaineNonVide;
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
            'tiers_id' => ['required', 'integer', 'min:1', $this->regleExisteDansLePerimetre(Tiers::class)],
            'type' => ['sometimes', 'string', 'in:attribution_compte,ouverture_piste'],
            'role_demande' => ['nullable', 'string', 'in:porteur,co_commercial'],
            'justification' => ['required', 'string', 'max:2000', $this->regleNonVideApresTrim('La justification est obligatoire (RG-29).')],

            'statut' => ['prohibited'],
            'decideur_id' => ['prohibited'],
            'decide_at' => ['prohibited'],
            'motif_decision' => ['prohibited'],
            'filiale_id' => ['prohibited'],
        ];
    }

    /**
     * RG-29 (CHECK en base) : role_demande OBLIGATOIRE si type vaut
     * 'ouverture_piste', INTERDIT si type vaut 'attribution_compte'. Arrete
     * ICI, en 422 de forme, AVANT la base — laisser le CHECK refuser
     * rendrait un 500 (meme raisonnement qu'EcritureDevisRequest sur
     * numero/externe).
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $type = $this->input('type', 'attribution_compte');
            $roleDemande = $this->input('role_demande');

            if ($type === 'ouverture_piste' && ($roleDemande === null || $roleDemande === '')) {
                $validator->errors()->add('role_demande', 'Le role de la demande est obligatoire pour une ouverture de piste (RG-29).');
            }

            if ($type === 'attribution_compte' && $roleDemande !== null) {
                $validator->errors()->add('role_demande', "Le role de la demande n'est pas accepte pour une attribution de compte (RG-29).");
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'tiers_id.required' => 'Le tiers est obligatoire.',
            'justification.required' => 'La justification est obligatoire (RG-29).',
        ];
    }
}
