<?php

namespace Tests\Unit\Architecture;

use Modules\Core\Policies\ActivitePolicy;
use Modules\Core\Policies\ContactPolicy;
use Modules\Core\Policies\DevisPolicy;
use Modules\Core\Policies\PistePolicy;
use Modules\Core\Policies\TiersPolicy;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * ARCHI-L2 § ADR-L2-02, GARDE 1 (forme) — « Aucune occurrence de `if (`,
 * `else`, `?:`, `??`, `foreach` dans un fichier de
 * app/Modules/*Policies/*Policy.php, et exactement UN `return` par methode
 * publique. » Ecrit en Pest/PHPUnit (parcours de fichiers ET reflexion),
 * pas en grep de revue, pour tourner dans `php artisan test`.
 *
 * LIMITE NOMMEE, recopiee du contrat : ne couvre ni les methodes privees, ni
 * les predicats du MODELE (Piste::estCoCommercial()...). Elle protege le
 * COMPOSEUR de roles, pas le predicat metier — c'est suffisant pour
 * BUG-L1-14, qui est un defaut du composeur.
 */
class FormeDesPoliciesCommercialesTest extends TestCase
{
    /**
     * @var list<string>
     */
    private const MOTIFS_INTERDITS = ['if (', 'else', '?:', '??', 'foreach'];

    /**
     * @return list<class-string>
     */
    private function classesDePoliciesCommerciales(): array
    {
        return [
            TiersPolicy::class,
            ContactPolicy::class,
            PistePolicy::class,
            ActivitePolicy::class,
            DevisPolicy::class,
        ];
    }

    public function test_aucun_flot_de_controle_dans_les_policies_commerciales(): void
    {
        $racine = dirname(__DIR__, 3);
        $violations = [];

        foreach ($this->classesDePoliciesCommerciales() as $classe) {
            $chemin = $racine.'/app/Modules/Core/Policies/'.class_basename($classe).'.php';
            $contenu = file_get_contents($chemin);

            if ($contenu === false) {
                $violations[] = "{$chemin} : introuvable.";

                continue;
            }

            // Le CODE seul est examine, jamais les commentaires/docblocs :
            // la docstring de ce fichier CITE les motifs interdits pour les
            // expliquer, ce qui serait sinon un faux positif (meme demarche
            // que tests/Unit/Architecture/IsolationSuiviPilotageTest).
            $code = $this->codeSansCommentaires($contenu);

            foreach (self::MOTIFS_INTERDITS as $motif) {
                if (str_contains($code, $motif)) {
                    $violations[] = "{$classe} contient le motif interdit « {$motif} ».";
                }
            }
        }

        $this->assertSame([], $violations, "Flot de controle detecte dans une Policy commerciale :\n".implode("\n", $violations));
    }

    public function test_exactement_un_return_par_methode_publique_des_policies_commerciales(): void
    {
        $violations = [];
        $methodesExaminees = 0;

        foreach ($this->classesDePoliciesCommerciales() as $classe) {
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
