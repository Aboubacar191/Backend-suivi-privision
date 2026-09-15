<?php

namespace Modules\Core\Models;

use Database\Factories\Core\FonctionDecisionnelleFactory;

/**
 * ARCHI-L1 § modele_donnees « core.fonction_decisionnelle » — EF-2.2, US-17.
 * Consommee en L2 par core.contact et le spectre de decision (L3).
 */
class FonctionDecisionnelle extends Referentiel
{
    protected $table = 'core.fonction_decisionnelle';

    protected static function newFactory(): FonctionDecisionnelleFactory
    {
        return FonctionDecisionnelleFactory::new();
    }
}
