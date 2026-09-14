<?php

use App\Providers\AppServiceProvider;
use Modules\Core\CoreServiceProvider;
use Modules\Pilotage\PilotageServiceProvider;
use Modules\Suivi\SuiviServiceProvider;

return [
    AppServiceProvider::class,
    // RGL0-03 — chaque module enregistre explicitement ses migrations
    // (database/migrations/{core,suivi,pilotage}) via loadMigrationsFrom().
    CoreServiceProvider::class,
    SuiviServiceProvider::class,
    PilotageServiceProvider::class,
];
