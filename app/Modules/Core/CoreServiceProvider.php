<?php

namespace Modules\Core;

use Illuminate\Support\ServiceProvider;

/**
 * Point d'entree du module core (app/Modules/Core).
 *
 * RGL0-03 — Laravel ne scanne pas les sous-dossiers de database/migrations :
 * chaque module enregistre explicitement le sien via loadMigrationsFrom().
 * core est le proprietaire du dictionnaire de donnees (docs/architecture.md) ;
 * ses migrations doivent se resoudre avant celles de suivi et de pilotage,
 * ce que garantit la plage de numerotation reservee 000001-000199
 * (docs/schema-donnees.md).
 *
 * Prouve aussi le chargement PSR-4 de l'espace de noms Modules\Core (CA-03) :
 * cette classe est instanciee par le conteneur au demarrage de l'application
 * (bootstrap/providers.php).
 */
class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(database_path('migrations/core'));
    }
}
