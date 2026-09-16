<?php

namespace Modules\Core\Http\Resources\Concerns;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * ARCHI-L1 § standards.format_date — ISO 8601 en transit.
 *
 * Les modeles cloisonnes (Modules\Core\Models\Utilisateur,
 * Modules\Core\Models\PerimetreSupervision, Modules\Core\Models\Referentiel
 * et ses sous-classes...) sont GELES (hors perimetre de cette mission) et
 * declarent leurs casts via la methode `casts(): array` introduite par
 * Laravel 11, que Larastan (verifie ici en v3.12) ne resout pas encore pour
 * l'inference des proprietes magiques : il retombe sur le type de colonne
 * brut (string|null) au lieu de \Illuminate\Support\Carbon. La valeur
 * EST neanmoins une instance Carbon a l'execution (le cast s'applique
 * normalement) ; cette fermeture le confirme explicitement au lieu de
 * forcer le type via un commentaire @var (interdit par la consigne
 * phpstan : « Do not use assert() or inline @var PHPDoc tag »).
 */
trait FormateDate
{
    protected function dateVersJson(mixed $valeur): ?string
    {
        if ($valeur === null) {
            return null;
        }

        if ($valeur instanceof CarbonInterface) {
            return $valeur->toJSON();
        }

        return Carbon::parse((string) $valeur)->toJSON();
    }
}
