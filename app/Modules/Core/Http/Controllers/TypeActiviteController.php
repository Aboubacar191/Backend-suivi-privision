<?php

namespace Modules\Core\Http\Controllers;

use Modules\Core\Http\Requests\EcritureTypeActivitePartielleRequest;
use Modules\Core\Http\Requests\EcritureTypeActiviteRequest;
use Modules\Core\Http\Requests\OrdreTypesActiviteRequest;
use Modules\Core\Models\TypeActivite;

/**
 * API-L1 /referentiels/types-activite — EF-2.1, RG-P12. ADR-L1-06. Seul des
 * cinq a utiliser des FormRequest dediees (compte_rdv) plutot que les
 * classes communes ; la classe et le controleur restent neanmoins
 * factorises via ReferentielControllerAbstrait.
 */
class TypeActiviteController extends ReferentielControllerAbstrait
{
    protected function modele(): string
    {
        return TypeActivite::class;
    }

    protected function codeConflit(): string
    {
        return 'EF-2.1';
    }

    protected function requeteCreation(): string
    {
        return EcritureTypeActiviteRequest::class;
    }

    protected function requeteModification(): string
    {
        return EcritureTypeActivitePartielleRequest::class;
    }

    protected function requeteOrdre(): string
    {
        return OrdreTypesActiviteRequest::class;
    }
}
