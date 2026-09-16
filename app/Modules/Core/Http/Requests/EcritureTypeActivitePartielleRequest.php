<?php

namespace Modules\Core\Http\Requests;

/**
 * API-L1 PATCH /referentiels/types-activite/{id}, schema
 * EcritureTypeActivitePartielle — RG-18, CA-24, RG-P12.
 */
class EcritureTypeActivitePartielleRequest extends EcritureElementReferentielPartielleRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'compte_rdv' => ['sometimes', 'boolean'],
        ]);
    }
}
