<?php

namespace Modules\Core\Http\Requests;

/**
 * API-L1 POST /referentiels/types-activite, schema EcritureTypeActivite —
 * EF-2.1, RG-P12. Seul des cinq referentiels a porter compte_rdv.
 */
class EcritureTypeActiviteRequest extends EcritureElementReferentielRequest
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
