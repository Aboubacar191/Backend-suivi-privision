<?php

namespace Modules\Core\Exceptions;

use RuntimeException;

/**
 * RG-18, CA-24 — un element de referentiel ne se supprime jamais
 * physiquement, seulement il se desactive (actif = false). Levee par
 * Modules\Core\Models\Referentiel::booted() sur l'evenement Eloquent
 * deleting().
 */
class SuppressionReferentielInterdite extends RuntimeException
{
    public function __construct(string $modele, int|string|null $id)
    {
        parent::__construct(sprintf(
            'RG-18 : suppression physique interdite sur [%s] id=%s — desactiver (actif=false), ne pas supprimer.',
            $modele,
            $id === null ? 'null' : (string) $id,
        ));
    }
}
