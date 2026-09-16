<?php

namespace Modules\Core\Http\Controllers;

use Modules\Core\Http\Requests\EcritureElementReferentielPartielleRequest;
use Modules\Core\Http\Requests\EcritureElementReferentielRequest;
use Modules\Core\Http\Requests\OrdreOriginesContactRequest;
use Modules\Core\Models\OrigineContact;

/**
 * API-L1 /referentiels/origines-contact — EF-2.3. ADR-L1-06.
 */
class OrigineContactController extends ReferentielControllerAbstrait
{
    protected function modele(): string
    {
        return OrigineContact::class;
    }

    protected function codeConflit(): string
    {
        return 'EF-2.3';
    }

    protected function requeteCreation(): string
    {
        return EcritureElementReferentielRequest::class;
    }

    protected function requeteModification(): string
    {
        return EcritureElementReferentielPartielleRequest::class;
    }

    protected function requeteOrdre(): string
    {
        return OrdreOriginesContactRequest::class;
    }
}
