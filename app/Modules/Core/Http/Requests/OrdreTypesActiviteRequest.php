<?php

namespace Modules\Core\Http\Requests;

use Modules\Core\Models\TypeActivite;

class OrdreTypesActiviteRequest extends EcritureOrdreRequest
{
    public function modele(): string
    {
        return TypeActivite::class;
    }
}
