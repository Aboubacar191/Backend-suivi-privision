<?php

namespace Modules\Core\Models;

use Database\Factories\Core\MotifPerteFactory;
use Modules\Core\Enums\NatureCloisonnement;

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
