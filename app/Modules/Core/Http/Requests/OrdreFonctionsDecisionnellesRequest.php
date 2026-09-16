<?php

namespace Modules\Core\Http\Requests;

use Modules\Core\Models\FonctionDecisionnelle;

class OrdreFonctionsDecisionnellesRequest extends EcritureOrdreRequest
{
    public function modele(): string
    {
        return FonctionDecisionnelle::class;
    }
}
