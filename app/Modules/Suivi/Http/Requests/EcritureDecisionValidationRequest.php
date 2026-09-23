<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * API-L4 POST /suivi/devis/{id}/validation, schema EcritureDecisionValidation
 * — RG-31. Le valideur APPROUVE ou REJETTE le niveau en attente qui le
 * concerne.
 *
 * decision : 'en_attente' est HORS ENUM, on ne fait pas reculer une
 * validation (422 de forme, sans code, si demande).
 *
 * commentaire : OBLIGATOIRE ET NON VIDE quand decision vaut 'rejete' (CHECK
 * en base, double ici cote FORME pour ne jamais laisser un CHECK viole
 * produire un 500) ; facultatif sur une approbation. max 2000 (longueur
 * fixee par API-L4/ARCHI-L4 modele_donnees, recopiee et non inventee).
 *
 * niveau : GARDE-FOU FACULTATIF, jamais une commande — le niveau reellement
 * decide est resolu par le serveur (le plus petit niveau 'en_attente' du
 * devis). Une valeur presente et differente du niveau reel produit un 409
 * 'validation_niveau_precedent_en_attente' (Modules\Suivi\Services\
 * CircuitValidationDevis::decider), jamais un 422.
 *
 * valideur_id, decide_at, devis_id : PROHIBITED — le valideur est
 * l'appelant authentifie, jamais un champ du corps ; l'accepter ouvrirait
 * l'usurpation que les trois filets de separation des taches (trigger,
 * Policy, service) cherchent a fermer.
 */
class EcritureDecisionValidationRequest extends FormRequest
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
            'decision' => ['required', 'string', 'in:approuve,rejete'],
            'commentaire' => ['nullable', 'string', 'max:2000'],
            'niveau' => ['nullable', 'integer', 'in:1,2'],

            'valideur_id' => ['prohibited'],
            'decide_at' => ['prohibited'],
            'devis_id' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->input('decision') === 'rejete' && trim((string) $this->input('commentaire')) === '') {
                $validator->errors()->add('commentaire', 'Le commentaire est obligatoire pour un rejet.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'decision.required' => 'La decision est obligatoire.',
            'decision.in' => "La decision doit valoir 'approuve' ou 'rejete'.",
        ];
    }
}
