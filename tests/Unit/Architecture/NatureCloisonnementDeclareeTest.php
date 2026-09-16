<?php

namespace Tests\Unit\Architecture;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use SplFileInfo;

/**
 * ARCHI-L1-ADDENDUM, conventions.strategie_tests.test_d_architecture_2 —
 * « Tout modele utilisant AppartientAFiliale declare natureCloisonnement()
 * dans SA PROPRE classe — verifie par reflexion :
 * (new ReflectionMethod($modele, 'natureCloisonnement'))->getDeclaringClass()
 * ->getName() === $modele. Le defaut du trait ne dispense pas de la
 * declaration ; il protege seulement celui qui l'oublie. »
 *
 * Ne porte que sur les classes CONCRETES (instanciables) : une classe
 * abstraite (Modules\Core\Models\Referentiel) qui se contente d'utiliser le
 * trait n'est jamais interrogee directement — ce sont ses cinq sous-classes
 * concretes qui portent chacune leur propre declaration (ADR-L1-11 point 5).
 * Extension pur PHPUnit (aucune dependance au framework autre que Laravel
 * pour l'autoload des classes) : ce test tourne meme si l'application ne
 * boote pas completement.
 */
class NatureCloisonnementDeclareeTest extends TestCase
{
    public function test_chaque_modele_concret_utilisant_le_trait_declare_sa_propre_nature(): void
    {
        $racine = dirname(__DIR__, 3);
        $manquants = [];

        foreach ($this->classesDeModeles($racine) as $classe) {
            if (! is_subclass_of($classe, Model::class)) {
                continue;
            }

            $reflexion = new ReflectionClass($classe);

            if ($reflexion->isAbstract()) {
                continue;
            }

            if (! in_array(AppartientAFiliale::class, class_uses_recursive($classe), true)) {
                continue;
            }

            $methode = new ReflectionMethod($classe, 'natureCloisonnement');

            if ($methode->getDeclaringClass()->getName() !== $classe) {
                $manquants[] = $classe;
            }
        }

        $this->assertSame(
            [],
            $manquants,
            "Modele(s) utilisant AppartientAFiliale sans declarer natureCloisonnement() dans leur PROPRE classe :\n".implode("\n", $manquants)
        );
    }

    // Contre-epreuve : la liste n'est pas vide (le test ne passe pas
    // « par defaut » faute de candidats a examiner).
    public function test_la_liste_des_candidats_nest_pas_vide(): void
    {
        $racine = dirname(__DIR__, 3);
        $candidats = [];

        foreach ($this->classesDeModeles($racine) as $classe) {
            if (is_subclass_of($classe, Model::class)
                && ! (new ReflectionClass($classe))->isAbstract()
                && in_array(AppartientAFiliale::class, class_uses_recursive($classe), true)) {
                $candidats[] = $classe;
            }
        }

        $this->assertNotEmpty($candidats, 'Aucun modele candidat trouve : le test ne verifie rien.');
        $this->assertGreaterThanOrEqual(6, count($candidats), 'Les six modeles de L1 (equipe + cinq referentiels) sont attendus au minimum.');
    }

    /**
     * @return list<class-string>
     */
    private function classesDeModeles(string $racine): array
    {
        $classes = [];

        foreach (glob($racine.'/app/Modules/*', GLOB_ONLYDIR) ?: [] as $module) {
            $dossierModels = $module.'/Models';

            if (! is_dir($dossierModels)) {
                continue;
            }

            $iterateur = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dossierModels, RecursiveDirectoryIterator::SKIP_DOTS)
            );

            foreach ($iterateur as $fichier) {
                /** @var SplFileInfo $fichier */
                if ($fichier->getExtension() !== 'php') {
                    continue;
                }

                $classe = $this->classeDepuisFichier($fichier->getPathname());

                if ($classe !== null && class_exists($classe)) {
                    $classes[] = $classe;
                }
            }
        }

        return $classes;
    }

    private function classeDepuisFichier(string $chemin): ?string
    {
        $contenu = file_get_contents($chemin);

        if ($contenu === false) {
            return null;
        }

        if (preg_match('/^namespace\s+([^;]+);/m', $contenu, $matchesEspace) !== 1) {
            return null;
        }

        if (preg_match('/^(?:abstract\s+|final\s+)*class\s+(\w+)/m', $contenu, $matchesClasse) !== 1) {
            return null;
        }

        return trim($matchesEspace[1]).'\\'.$matchesClasse[1];
    }
}
