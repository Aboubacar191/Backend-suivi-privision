<?php

namespace Modules\Core\Http\Controllers;

use Modules\Core\Http\Requests\EcritureElementReferentielPartielleRequest;
use Modules\Core\Http\Requests\EcritureElementReferentielRequest;
use Modules\Core\Http\Requests\OrdreCategoriesSolutionRequest;
use Modules\Core\Models\CategorieSolution;

/**
 * API-L1 /referentiels/categories-solution — EF-2.4. ADR-L1-06.
 */
class CategorieSolutionController extends ReferentielControllerAbstrait
{
    protected function modele(): string
    {
        return CategorieSolution::class;
    }

    protected function codeConflit(): string
    {
        return 'EF-2.4';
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
        return OrdreCategoriesSolutionRequest::class;
    }
}
