<?php

namespace Modules\Core\Models;

use Database\Factories\Core\CategorieSolutionFactory;
use Modules\Core\Enums\NatureCloisonnement;

/**
 * ARCHI-L1 § modele_donnees « core_categorie_solution » — EF-2.4, US-17.
 * Vit dans core (et non dans suivi) : pilotage la lit pour EF-P2.3
 * (RGL0-04).
 */
class CategorieSolution extends Referentiel
{
    protected $table = 'core_categorie_solution';

    protected static function newFactory(): CategorieSolutionFactory
    {
        return CategorieSolutionFactory::new();
    }

    /**
     * ARCHI-L1-ADDENDUM § standards.nature_de_cloisonnement_d_un_modele,
     * ADR-L1-11 point (5) — parametrage de filiale (C L M pour
     * admin_groupe), pas du contenu commercial.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Structure;
    }
}
