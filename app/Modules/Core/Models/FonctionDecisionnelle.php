<?php

namespace Modules\Core\Models;

use Database\Factories\Core\FonctionDecisionnelleFactory;
use Modules\Core\Enums\NatureCloisonnement;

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
