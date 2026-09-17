<?php

namespace Tests\Unit\Architecture;

use Illuminate\Contracts\Queue\ShouldQueue;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;

/**
 * ARCHI-L2 § ADR-L2-01, conventions.strategie_tests.test_d_architecture_evenements_2
 * — « Tout ecouteur de Modules/Suivi/Listeners et Modules/Pilotage/Listeners
 * est enregistre sur une classe ou une interface de Modules\Core\Events.
 * Vide en L2 (aucun ecouteur n'existe encore) et VOLONTAIREMENT ECRIT EN L2 :
 * ecrit apres coup, il serait ecrit pour valider ce qui existe deja. »
 *
 * Ce test est donc un FILET POUR L3 ET L5 : le premier ecouteur qui branche
 * sur un evenement d'un autre module (ou qui oublie ShouldQueue) le fait
 * echouer, ici, avant meme d'ecrire un controleur.
 */
class EcouteursEnregistresSurEvenementsCoreTest extends TestCase
{
    public function test_tout_ecouteur_de_suivi_ou_pilotage_implemente_shouldqueue_et_ecoute_un_evenement_core(): void
    {
        $racine = dirname(__DIR__, 3);
        $violations = [];
        $ecouteursTrouves = 0;

        foreach (['Suivi', 'Pilotage'] as $module) {
            $dossier = "{$racine}/app/Modules/{$module}/Listeners";

            foreach (glob($dossier.'/*.php') ?: [] as $fichier) {
                $contenu = file_get_contents($fichier);

                if ($contenu === false || preg_match('/^class\s+(\w+)/m', $contenu, $matches) !== 1) {
                    continue;
                }

                $ecouteursTrouves++;
                $classe = "Modules\\{$module}\\Listeners\\{$matches[1]}";
                $violations = [...$violations, ...$this->violationsDeLecouteur($classe)];
            }
        }

        $this->assertSame([], $violations, "Ecouteur(s) non conforme(s) :\n".implode("\n", $violations));

        // ARCHI-L3 § ADR-L3-01 — CONTRE-EPREUVE MISE A JOUR : cette
        // assertion etait VOLONTAIREMENT figee a 0 en L2 (« aucun ecouteur
        // n'existe encore ») pour prouver que ce test ne « valide pas ce qui
        // existe deja ». L3 est le lot QUI ECRIT le premier ecouteur
        // (Suivi\Listeners\RecalculerCouvertureApresActivite,
        // ADR-L3-01) : la contre-epreuve devient donc « au moins un
        // ecouteur existe et est examine », pas « zero » — sinon ce test
        // passerait desormais vide de sens (aucun ecouteur inspecte) au lieu
        // d'echouer franchement. Le filet reel de ce test reste
        // violationsDeLecouteur() ci-dessus (ShouldQueue + typage sur
        // Modules\Core\Events), inchange.
        $this->assertGreaterThan(0, $ecouteursTrouves, 'Aucun ecouteur trouve : le test ne verifie plus rien (L3+).');
    }

    /**
     * @return list<string>
     */
    private function violationsDeLecouteur(string $classe): array
    {
        if (! class_exists($classe)) {
            return ["{$classe} : fichier trouve mais classe non chargeable."];
        }

        $violations = [];
        $reflexion = new ReflectionClass($classe);

        if (! $reflexion->implementsInterface(ShouldQueue::class)) {
            $violations[] = "{$classe} n'implemente pas ShouldQueue (RGL2-01, ADR-L2-01 couche 1).";
        }

        $methode = $reflexion->hasMethod('handle') ? $reflexion->getMethod('handle') : null;
        $parametre = $methode?->getParameters()[0] ?? null;
        $type = $parametre?->getType();
        $nomType = $type instanceof ReflectionNamedType ? $type->getName() : null;

        if ($nomType === null || ! str_starts_with($nomType, 'Modules\\Core\\Events')) {
            $violations[] = "{$classe}::handle() ne porte pas un type de Modules\\Core\\Events (evenement ou interface).";
        }

        return $violations;
    }
}
