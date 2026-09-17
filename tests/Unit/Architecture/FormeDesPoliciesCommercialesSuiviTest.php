<?php

namespace Tests\Unit\Architecture;

use Modules\Suivi\Policies\ActionSuiviPolicy;
use Modules\Suivi\Policies\AffectationComptePolicy;
use Modules\Suivi\Policies\DemandeAttributionPolicy;
use Modules\Suivi\Policies\SolutionExistantePolicy;
use Modules\Suivi\Policies\SpectrePolicy;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * ARCHI-L3 § ADR-L3-06 — extension de
 * tests/Unit/Architecture/FormeDesPoliciesCommercialesTest.php (ecrit en L2,
 * hardcode les CINQ Policies de L2) aux CINQ Policies COMMERCIALES de L3 :
 * meme GARDE 1 (zero flot de controle, un seul `return` par methode
 * publique). Fichier SEPARE plutot qu'extension du fichier de L2, pour ne
 * pas modifier un test deja vert sur du code qu'il n'a pas vu naitre.
 */
class FormeDesPoliciesCommercialesSuiviTest extends TestCase
{
    /**
     * @var list<string>
     */
    private const MOTIFS_INTERDITS = ['if (', 'else', '?:', '??', 'foreach'];

    /**
     * @return list<class-string>
     */
    private function classesDePoliciesCommercialesDeSuivi(): array
    {
        return [
            AffectationComptePolicy::class,
            DemandeAttributionPolicy::class,
            SpectrePolicy::class,
            ActionSuiviPolicy::class,
            SolutionExistantePolicy::class,
        ];
    }

    public function test_aucun_flot_de_controle_dans_les_policies_commerciales_de_suivi(): void
    {
        $racine = dirname(__DIR__, 3);
        $violations = [];

        foreach ($this->classesDePoliciesCommercialesDeSuivi() as $classe) {
            $chemin = $racine.'/app/Modules/Suivi/Policies/'.class_basename($classe).'.php';
            $contenu = file_get_contents($chemin);

            if ($contenu === false) {
                $violations[] = "{$chemin} : introuvable.";

                continue;
            }

            $code = $this->codeSansCommentaires($contenu);

            foreach (self::MOTIFS_INTERDITS as $motif) {
                if (str_contains($code, $motif)) {
                    $violations[] = "{$classe} contient le motif interdit « {$motif} ».";
                }
            }
        }

        $this->assertSame([], $violations, "Flot de controle detecte dans une Policy commerciale de suivi :\n".implode("\n", $violations));
    }

    public function test_exactement_un_return_par_methode_publique_des_policies_commerciales_de_suivi(): void
    {
        $violations = [];
        $methodesExaminees = 0;

        foreach ($this->classesDePoliciesCommercialesDeSuivi() as $classe) {
            $reflexion = new ReflectionClass($classe);

            foreach ($reflexion->getMethods(ReflectionMethod::IS_PUBLIC) as $methode) {
                if ($methode->getDeclaringClass()->getName() !== $classe || $methode->isStatic()) {
                    continue;
                }

                $methodesExaminees++;
                $nombreDeReturn = $this->compterReturn($methode);

                if ($nombreDeReturn !== 1) {
                    $violations[] = "{$classe}::{$methode->getName()}() contient {$nombreDeReturn} return (attendu : 1).";
                }
            }
        }

        $this->assertSame([], $violations, "Nombre de return non conforme :\n".implode("\n", $violations));
        $this->assertGreaterThan(0, $methodesExaminees, 'Aucune methode examinee : le test ne verifie rien.');
    }

    private function codeSansCommentaires(string $contenu): string
    {
        $code = '';

        foreach (token_get_all($contenu) as $jeton) {
            if (is_array($jeton)) {
                if ($jeton[0] === T_COMMENT || $jeton[0] === T_DOC_COMMENT) {
                    continue;
                }

                $code .= $jeton[1];

                continue;
            }

            $code .= $jeton;
        }

        return $code;
    }

    private function compterReturn(ReflectionMethod $methode): int
    {
        $fichier = $methode->getFileName();
        $debut = $methode->getStartLine();
        $fin = $methode->getEndLine();

        if ($fichier === false || $debut === false || $fin === false) {
            return -1;
        }

        $lignes = file($fichier);

        if ($lignes === false) {
            return -1;
        }

        $source = '<?php '.implode('', array_slice($lignes, $debut - 1, $fin - $debut + 1));
        $compte = 0;

        foreach (token_get_all($source) as $jeton) {
            if (is_array($jeton) && $jeton[0] === T_RETURN) {
                $compte++;
            }
        }

        return $compte;
    }
}
