<?php

namespace Modules\Core\Http\Controllers;

use Modules\Core\Http\Requests\EcritureElementReferentielPartielleRequest;
use Modules\Core\Http\Requests\EcritureElementReferentielRequest;
use Modules\Core\Http\Requests\OrdreMotifsPerteRequest;
use Modules\Core\Models\MotifPerte;

/**
 * API-L1 /referentiels/motifs-perte — EF-2.5. ADR-L1-06.
 */
class MotifPerteController extends ReferentielControllerAbstrait
{
    protected function modele(): string
    {
        return MotifPerte::class;
    }

    protected function codeConflit(): string
    {
        return 'EF-2.5';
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
        return OrdreMotifsPerteRequest::class;
    }
}
