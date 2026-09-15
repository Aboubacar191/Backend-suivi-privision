<?php

namespace Modules\Core\Models;

use Database\Factories\Core\OrigineContactFactory;

/**
 * ARCHI-L1 § modele_donnees « core.origine_contact » — EF-2.1, US-17.
 * Cible d'une FK de core.piste (L2).
 */
class OrigineContact extends Referentiel
{
    protected $table = 'core.origine_contact';

    protected static function newFactory(): OrigineContactFactory
    {
        return OrigineContactFactory::new();
    }
}
