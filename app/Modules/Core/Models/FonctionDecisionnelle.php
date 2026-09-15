<?php

namespace Modules\Core\Models;

/**
 * ARCHI-L1 § modele_donnees « core.fonction_decisionnelle » — EF-2.2, US-17.
 * Consommee en L2 par core.contact et le spectre de decision (L3).
 */
class FonctionDecisionnelle extends Referentiel
{
    protected $table = 'core.fonction_decisionnelle';
}
