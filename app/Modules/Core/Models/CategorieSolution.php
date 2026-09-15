<?php

namespace Modules\Core\Models;

use Database\Factories\Core\CategorieSolutionFactory;

/**
 * ARCHI-L1 § modele_donnees « core.categorie_solution » — EF-2.4, US-17.
 * Vit dans core (et non dans suivi) : pilotage la lit pour EF-P2.3
 * (RGL0-04).
 */
class CategorieSolution extends Referentiel
{
    protected $table = 'core.categorie_solution';

    protected static function newFactory(): CategorieSolutionFactory
    {
        return CategorieSolutionFactory::new();
    }
}
