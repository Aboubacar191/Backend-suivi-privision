<?php

namespace Tests\Feature\Core;

use Modules\Core\CoreServiceProvider;
use Modules\Pilotage\PilotageServiceProvider;
use Modules\Suivi\SuiviServiceProvider;
use Tests\TestCase;

/**
 * CA-03, RGL0-03 — les trois ServiceProviders de module sont enregistres par
 * l'application (bootstrap/providers.php) et enregistrent chacun le chemin
 * de migrations de leur module via loadMigrationsFrom().
 *
 * Ce test boote l'application Laravel complete (Tests\TestCase) mais
 * n'ouvre AUCUNE connexion base de donnees : consulter les chemins connus du
 * migrator ne declenche aucune requete SQL, php artisan migrate n'est jamais
 * appele.
 */
class ModulesServiceProvidersTest extends TestCase
{
    public function test_les_trois_service_providers_de_module_sont_enregistres(): void
    {
        $this->assertTrue($this->app->providerIsLoaded(CoreServiceProvider::class));
        $this->assertTrue($this->app->providerIsLoaded(SuiviServiceProvider::class));
        $this->assertTrue($this->app->providerIsLoaded(PilotageServiceProvider::class));
    }

    public function test_le_migrator_connait_les_trois_chemins_de_migrations_par_module(): void
    {
        $chemins = collect(app('migrator')->paths())
            ->map(fn (string $chemin) => str_replace('\\', '/', $chemin))
            ->all();

        $this->assertTrue(
            collect($chemins)->contains(fn (string $c) => str_ends_with($c, 'migrations/core')),
            'RGL0-03 : database/migrations/core absent des chemins charges par loadMigrationsFrom'
        );
        $this->assertTrue(
            collect($chemins)->contains(fn (string $c) => str_ends_with($c, 'migrations/suivi')),
            'RGL0-03 : database/migrations/suivi absent des chemins charges par loadMigrationsFrom'
        );
        $this->assertTrue(
            collect($chemins)->contains(fn (string $c) => str_ends_with($c, 'migrations/pilotage')),
            'RGL0-03 : database/migrations/pilotage absent des chemins charges par loadMigrationsFrom'
        );
    }
}
