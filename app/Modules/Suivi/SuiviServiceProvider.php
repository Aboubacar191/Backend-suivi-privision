<?php

namespace Modules\Suivi;

use Illuminate\Support\ServiceProvider;

/**
 * Point d'entree du module suivi (app/Modules/Suivi) — CRM Groupe.
 *
 * RGL0-03 — enregistrement explicite de database/migrations/suivi, plage de
 * numerotation reservee 000200-000399 (docs/schema-donnees.md).
 *
 * RGL0-04 — interdiction non negociable : ce module ne reference JAMAIS la
 * chaine 'Modules\Pilotage' (aucun use, aucun nom pleinement qualifie, aucune
 * resolution dynamique de classe) et ne cree AUCUNE cle etrangere ni requete
 * vers le schema pilotage. Toute communication entre suivi et pilotage passe
 * exclusivement par les evenements de core (docs/architecture.md). Verifie
 * par un test dedie de non-couplage, CA-06
 * (tests/Unit/Architecture/IsolationSuiviPilotageTest.php).
 *
 * Prouve aussi le chargement PSR-4 de l'espace de noms Modules\Suivi (CA-03).
 */
class SuiviServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(database_path('migrations/suivi'));
    }
}
