<?php

namespace Modules\Core\Models;

use Database\Factories\Core\OrigineContactFactory;
use Modules\Core\Enums\NatureCloisonnement;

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
