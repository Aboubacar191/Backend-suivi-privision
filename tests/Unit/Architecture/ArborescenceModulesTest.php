<?php

namespace Tests\Unit\Architecture;

use Modules\Core\CoreServiceProvider;
use Modules\Pilotage\PilotageServiceProvider;
use Modules\Suivi\SuiviServiceProvider;
use PHPUnit\Framework\TestCase;

/**
 * CA-03 — app/Modules/{Core,Suivi,Pilotage} existent, chacun avec les
 * sous-dossiers requis, et sont charges par l'autoloader PSR-4.
 *
 * Le simple fait que cette classe utilise ces trois FQCN et s'execute prouve
 * le chargement PSR-4 (autoload "Modules\\": "app/Modules/" de composer.json) :
 * si le mapping etait absent ou incorrect, la resolution de classe
 * echouerait avant meme l'execution du test (autoload optimise = classmap).
 */
class ArborescenceModulesTest extends TestCase
{
    private const SOUS_DOSSIERS = [
        'Models', 'Services', 'Policies',
        'Http/Controllers', 'Http/Requests', 'Http/Resources',
        'Events', 'Listeners', 'Contracts',
    ];

    public function test_chaque_module_possede_les_sous_dossiers_requis(): void
    {
        $racine = dirname(__DIR__, 3).'/app/Modules';

        foreach (['Core', 'Suivi', 'Pilotage'] as $module) {
            foreach (self::SOUS_DOSSIERS as $sousDossier) {
                $this->assertDirectoryExists(
                    "{$racine}/{$module}/{$sousDossier}",
                    "app/Modules/{$module}/{$sousDossier} est absent (CA-03)."
                );
            }
        }
    }

    public function test_les_trois_service_providers_de_module_sont_charges_par_psr4(): void
    {
        $this->assertTrue(class_exists(CoreServiceProvider::class));
        $this->assertTrue(class_exists(SuiviServiceProvider::class));
        $this->assertTrue(class_exists(PilotageServiceProvider::class));
    }
}
