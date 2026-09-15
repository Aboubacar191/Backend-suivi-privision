<?php

namespace Modules\Core\Models;

use Database\Factories\Core\MotifPerteFactory;

/**
 * ARCHI-L1 § modele_donnees « core.motif_perte » — EF-2.5, US-17. Couvre la
 * perte ET l'abandon.
 */
class MotifPerte extends Referentiel
{
    protected $table = 'core.motif_perte';

    protected static function newFactory(): MotifPerteFactory
    {
        return MotifPerteFactory::new();
    }
}
