<?php

namespace Modules\Core\Http\Requests;

use Modules\Core\Models\MotifPerte;

class OrdreMotifsPerteRequest extends EcritureOrdreRequest
{
    public function modele(): string
    {
        return MotifPerte::class;
    }
}
