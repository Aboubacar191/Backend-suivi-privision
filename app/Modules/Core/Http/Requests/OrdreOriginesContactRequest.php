<?php

namespace Modules\Core\Http\Requests;

use Modules\Core\Models\OrigineContact;

class OrdreOriginesContactRequest extends EcritureOrdreRequest
{
    public function modele(): string
    {
        return OrigineContact::class;
    }
}
