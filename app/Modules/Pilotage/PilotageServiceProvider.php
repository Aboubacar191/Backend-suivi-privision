<?php

namespace Modules\Pilotage;

use Illuminate\Support\ServiceProvider;

/**
 * Point d'entree du module pilotage (app/Modules/Pilotage) — Pilocom.
 *
 * RGL0-03 — enregistrement explicite de database/migrations/pilotage, plage
 * de numerotation reservee 000400-000599 (docs/schema-donnees.md).
 *
 * RGL0-04 — interdiction non negociable : ce module ne reference JAMAIS la
 * chaine 'Modules\Suivi' (aucun use, aucun nom pleinement qualifie, aucune
 * resolution dynamique de classe) et ne cree AUCUNE cle etrangere ni requete
 * vers le schema suivi. Toute communication entre suivi et pilotage passe
 * exclusivement par les evenements de core (docs/architecture.md). Verifie
 * par un test dedie de non-couplage, CA-06
 * (tests/Unit/Architecture/IsolationSuiviPilotageTest.php).
 *
 * Prouve aussi le chargement PSR-4 de l'espace de noms Modules\Pilotage (CA-03).
 */
class PilotageServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(database_path('migrations/pilotage'));
    }
}
