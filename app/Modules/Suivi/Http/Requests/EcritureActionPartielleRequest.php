<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * API-L3 PATCH /suivi/actions/{id}, schema EcritureActionPartielle — SEUL
 * chemin publie pour faire evoluer une action hors realisation. Cette
 * FormRequest ne PORTE AUCUNE REGLE DE GESTION (ARCHI-L3 conventions) :
 * elle arrete les refus de FORME, l'AIGUILLAGE vers reporter()/annuler()/
 * modifier() reste entierement dans le controleur (API-L3 le dit
 * explicitement).
 *
 * CHAMPS PROHIBITED (422 de forme, SANS code) : nb_reports,
 * activite_realisation_id, filiale_id, piste_id, affectation_id,
 * responsable_id. statut n'admet que { en_cours, annulee } — 'realisee' et
 * 'a_faire' sont HORS ENUM ici, jamais un 409 (ARB-L2-03).
 *
 * CORPS VIDE REFUSE (minProperties: 1 du contrat) : verifie explicitement,
 * car aucune regle 'sometimes'/'nullable' ne le ferait echouer seule.
 *
 * ANNULATION SEULE (RG-12) : si statut = 'annulee' est envoye, AUCUN autre
 * champ modifiable (libelle, priorite, echeance) ne peut l'accompagner —
 * reporter puis annuler dans le meme appel laisserait un nb_reports
 * incremente sur une action deja terminale.
 */
class EcritureActionPartielleRequest extends FormRequest
{
    /** @var list<string> */
    private const CHAMPS_MODIFIABLES = ['libelle', 'priorite', 'echeance', 'statut'];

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
            'libelle' => ['sometimes', 'string', 'min:1', 'max:255'],
            'priorite' => ['sometimes', 'string', 'in:basse,normale,haute'],
            'echeance' => ['sometimes', 'date_format:Y-m-d'],
            'statut' => ['sometimes', 'string', 'in:en_cours,annulee'],
            'motif' => ['nullable', 'string', 'max:2000'],

            'nb_reports' => ['prohibited'],
            'activite_realisation_id' => ['prohibited'],
            'filiale_id' => ['prohibited'],
            'piste_id' => ['prohibited'],
            'affectation_id' => ['prohibited'],
            'responsable_id' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $presents = array_intersect(array_keys($this->all()), self::CHAMPS_MODIFIABLES);

            if ($presents === []) {
                $validator->errors()->add('corps', 'Le corps ne peut pas etre vide : au moins un champ doit etre fourni.');

                return;
            }

            if ($this->input('statut') !== 'annulee') {
                return;
            }

            if (trim((string) $this->input('motif')) === '') {
                $validator->errors()->add('motif', "Le motif est obligatoire pour annuler une action.");
            }

            foreach (['libelle', 'priorite', 'echeance'] as $champ) {
                if ($this->has($champ)) {
                    $validator->errors()->add($champ, "Aucun autre champ ne peut accompagner une annulation.");
                }
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'statut.in' => "Le statut doit valoir 'en_cours' ou 'annulee' (voir POST .../realiser pour 'realisee').",
        ];
    }
}
