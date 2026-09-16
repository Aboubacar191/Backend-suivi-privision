<?php

namespace Modules\Core\Http\Controllers;

use Modules\Core\Http\Requests\EcritureElementReferentielPartielleRequest;
use Modules\Core\Http\Requests\EcritureElementReferentielRequest;
use Modules\Core\Http\Requests\OrdreFonctionsDecisionnellesRequest;
use Modules\Core\Models\FonctionDecisionnelle;

/**
 * API-L1 /referentiels/fonctions-decisionnelles — EF-2.2. ADR-L1-06.
 */
class FonctionDecisionnelleController extends ReferentielControllerAbstrait
{
    protected function modele(): string
    {
        return FonctionDecisionnelle::class;
    }

    protected function codeConflit(): string
    {
        return 'EF-2.2';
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
        return OrdreFonctionsDecisionnellesRequest::class;
    }
}
