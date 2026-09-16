<?php

namespace Modules\Core\Http\Requests;

use Modules\Core\Models\CategorieSolution;

class OrdreCategoriesSolutionRequest extends EcritureOrdreRequest
{
    public function modele(): string
    {
        return CategorieSolution::class;
    }
}
