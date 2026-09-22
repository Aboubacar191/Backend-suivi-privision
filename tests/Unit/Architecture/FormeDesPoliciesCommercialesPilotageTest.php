<?php

namespace Tests\Unit\Architecture;

use Modules\Pilotage\Policies\BaremeEntreePolicy;
use Modules\Pilotage\Policies\EntreePipelinePolicy;
use Modules\Pilotage\Policies\EvaluationPolicy;
use Modules\Pilotage\Policies\GrilleScoringPolicy;
use Modules\Pilotage\Policies\LigneOffrePolicy;
use Modules\Pilotage\Policies\ProbabiliteHistoriquePolicy;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * ARCHI-L5 § ADR-L5-07, seuils_qualite.occurrences_de_flot_de_controle_dans_les_policies
 * — extension de tests/Unit/Architecture/FormeDesPoliciesCommercialesSuiviTest.php
 * (L3) aux SIX Policies commerciales de L5 : meme GARDE 1 (zero flot de
 * controle, un seul `return` par methode publique). Fichier SEPARE, meme
 * raison qu'en L3 : ne pas modifier un test deja vert sur du code qu'il n'a
 * pas vu naitre.
 */
class FormeDesPoliciesCommercialesPilotageTest extends TestCase
{
    /**
     * @var list<string>
     */
    private const MOTIFS_INTERDITS = ['if (', 'else', '?:', '??', 'foreach'];

    /**
     * @return list<class-string>
     */
    private function classesDePoliciesCommercialesDePilotage(): array
    {
        return [
            LigneOffrePolicy::class,
            BaremeEntreePolicy::class,
            GrilleScoringPolicy::class,
            EntreePipelinePolicy::class,
            EvaluationPolicy::class,
            ProbabiliteHistoriquePolicy::class,
        ];
    }

    public function test_aucun_flot_de_controle_dans_les_policies_commerciales_de_pilotage(): void
    {
        $racine = dirname(__DIR__, 3);
        $violations = [];

        foreach ($this->classesDePoliciesCommercialesDePilotage() as $classe) {
            $chemin = $racine.'/app/Modules/Pilotage/Policies/'.class_basename($classe).'.php';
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

        $this->assertSame([], $violations, "Flot de controle detecte dans une Policy commerciale de pilotage :\n".implode("\n", $violations));
    }

    public function test_exactement_un_return_par_methode_publique_des_policies_commerciales_de_pilotage(): void
    {
        $violations = [];
        $methodesExaminees = 0;

        foreach ($this->classesDePoliciesCommercialesDePilotage() as $classe) {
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

    /**
     * RG-P20, EF-P2.4 — aucune des six Policies ne porte de methode
     * delete()/supprimer().
     */
    public function test_aucune_methode_delete_ou_supprimer_dans_les_policies_de_pilotage(): void
    {
        $violations = [];

        foreach ($this->classesDePoliciesCommercialesDePilotage() as $classe) {
            $reflexion = new ReflectionClass($classe);

            foreach ($reflexion->getMethods(ReflectionMethod::IS_PUBLIC) as $methode) {
                if ($methode->getDeclaringClass()->getName() !== $classe) {
                    continue;
                }

                if (in_array(strtolower($methode->getName()), ['delete', 'supprimer'], true)) {
                    $violations[] = "{$classe}::{$methode->getName()}()";
                }
            }
        }

        $this->assertSame([], $violations, "Methode delete/supprimer trouvee (RG-P20) :\n".implode("\n", $violations));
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
