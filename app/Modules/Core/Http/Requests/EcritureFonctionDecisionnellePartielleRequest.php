<?php

namespace Modules\Core\Http\Requests;

/**
 * API-L1 PATCH /referentiels/fonctions-decisionnelles/{id}, schema
 * EcritureFonctionDecisionnellePartielle — RG-18, CA-24, EF-2.2. Mirror
 * exact d'EcritureTypeActivitePartielleRequest.
 */
class EcritureFonctionDecisionnellePartielleRequest extends EcritureElementReferentielPartielleRequest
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
