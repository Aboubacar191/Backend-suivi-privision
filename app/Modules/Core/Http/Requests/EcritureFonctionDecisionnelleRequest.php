<?php

namespace Modules\Core\Http\Requests;

/**
 * API-L1 POST /referentiels/fonctions-decisionnelles, schema
 * EcritureFonctionDecisionnelle — EF-2.2. Demande directe (hors maquette) :
 * mirror exact d'EcritureTypeActiviteRequest, pour le second (et dernier) des
 * cinq referentiels a porter un champ propre (code, ecran 91).
 *
 * code est FACULTATIF ET NULLABLE : aucune donnee de demo n'existe pour le
 * deviner (migration 2026_10_09_000055), un client peut creer une fonction
 * decisionnelle sans le saisir tout de suite.
 */
class EcritureFonctionDecisionnelleRequest extends EcritureElementReferentielRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'code' => ['sometimes', 'nullable', 'string', 'max:10'],
        ]);
    }
}
