<?php

namespace Modules\Core\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Core\Models\Referentiel;

/**
 * API-L1 PUT /referentiels/{ressource}/ordre, schema EcritureOrdre — CA-23.
 * « Operation d'ensemble et transactionnelle : un identifiant hors de la
 * filiale du contexte fait echouer TOUTE la requete (422) ». L'existence de
 * chaque identifiant est verifiee au travers du modele parametre par la
 * sous-classe (modele()), dont le Global Scope
 * Modules\Core\Models\Scopes\FiltragePerimetreFiliale filtre deja sur
 * filialesAutorisees() : un identifiant hors perimetre n'est donc jamais
 * trouve, exactement l'effet demande, sans dupliquer la logique de
 * cloisonnement ici.
 *
 * Sous-classee cinq fois (une par referentiel), au meme titre que le
 * controleur abstrait (ADR-L1-06).
 */
abstract class EcritureOrdreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return class-string<Referentiel>
     */
    abstract public function modele(): string;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $modele = $this->modele();

        return [
            'elements' => ['required', 'array', 'min:1'],
            'elements.*.id' => [
                'required', 'integer', 'min:1', 'distinct',
                function (string $attribute, mixed $value, Closure $fail) use ($modele): void {
                    if (! $modele::query()->whereKey($value)->exists()) {
                        $fail("Cet element n'existe pas ou n'appartient pas a votre perimetre.");
                    }
                },
            ],
            'elements.*.ordre' => ['required', 'integer', 'min:0', 'max:32767'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'elements.required' => 'La liste des elements est obligatoire.',
            'elements.*.id.distinct' => 'Un element ne peut apparaitre plus dune fois.',
        ];
    }
}
