<?php

namespace Tests\Unit\Architecture;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\SerializesModels;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;

/**
 * ARCHI-L2 § ADR-L2-01, conventions.strategie_tests.test_d_architecture_evenements_1
 * — « Toute classe de Modules\Core\Events n'expose que des proprietes
 * scalaires promues public readonly, implemente ShouldDispatchAfterCommit,
 * et n'utilise PAS SerializesModels. Verifie par reflexion. »
 *
 * Pur PHPUnit, aucune dependance au framework Laravel autre que l'autoload :
 * tourne meme si l'application ne boote pas.
 */
class FormeDesEvenementsCoreTest extends TestCase
{
    /**
     * @return list<class-string>
     */
    private function classesDEvenements(): array
    {
        $racine = dirname(__DIR__, 3);
        $dossier = $racine.'/app/Modules/Core/Events';
        $classes = [];

        foreach (glob($dossier.'/*.php') ?: [] as $fichier) {
            $contenu = file_get_contents($fichier);

            if ($contenu === false || preg_match('/^(?:final\s+)?class\s+(\w+)/m', $contenu, $matches) !== 1) {
                continue;
            }

            $classes[] = 'Modules\\Core\\Events\\'.$matches[1];
        }

        return $classes;
    }

    public function test_la_liste_des_evenements_nest_pas_vide(): void
    {
        $classes = $this->classesDEvenements();

        // SEPT classes PHP pour SIX evenements CONCEPTUELS (ADR-L2-01,
        // architecture.md) : PistePerdue et PisteAbandonnee sont DEUX
        // classes distinctes pour un seul « evenement de sortie de piste »
        // (SortieDePiste, motif metier + comptage separe en L7), plus
        // PisteQualifiee, ActiviteEnregistree, DevisEmis, DevisAccepte,
        // SpectreMisAJour.
        $this->assertCount(7, $classes, 'Les SEPT classes portant les SIX evenements core doivent exister dans app/Modules/Core/Events.');
    }

    public function test_toute_classe_devenement_est_finale_et_implemente_should_dispatch_after_commit(): void
    {
        foreach ($this->classesDEvenements() as $classe) {
            $reflexion = new ReflectionClass($classe);

            $this->assertTrue($reflexion->isFinal(), "{$classe} doit etre final (ADR-L2-01).");
            $this->assertTrue(
                $reflexion->implementsInterface(ShouldDispatchAfterCommit::class),
                "{$classe} doit implementer ShouldDispatchAfterCommit (ADR-L2-01 point 4)."
            );
        }
    }

    public function test_aucune_classe_devenement_nutilise_serializes_models(): void
    {
        foreach ($this->classesDEvenements() as $classe) {
            $reflexion = new ReflectionClass($classe);

            $this->assertNotContains(
                SerializesModels::class,
                $reflexion->getTraitNames(),
                "{$classe} n'utilise PAS SerializesModels (ADR-L2-01, piege 1 : rechargement hors cloisonnement)."
            );
        }
    }

    public function test_toute_propriete_promue_est_publique_readonly_et_scalaire(): void
    {
        foreach ($this->classesDEvenements() as $classe) {
            $reflexion = new ReflectionClass($classe);
            $constructeur = $reflexion->getConstructor();

            if ($constructeur === null) {
                continue;
            }

            foreach ($constructeur->getParameters() as $parametre) {
                if (! $parametre->isPromoted()) {
                    continue;
                }

                $propriete = $reflexion->getProperty($parametre->getName());

                $this->assertTrue(
                    $propriete->isPublic(),
                    "{$classe}::\${$parametre->getName()} doit etre public (ADR-L2-01)."
                );
                $this->assertTrue(
                    $propriete->isReadOnly(),
                    "{$classe}::\${$parametre->getName()} doit etre readonly (ADR-L2-01)."
                );

                $type = $parametre->getType();
                $this->assertInstanceOf(ReflectionNamedType::class, $type, "{$classe}::\${$parametre->getName()} doit porter un type nomme.");
                /** @var ReflectionNamedType $type */
                $this->assertTrue(
                    $type->isBuiltin(),
                    "{$classe}::\${$parametre->getName()} doit etre SCALAIRE (int, string, ?int...), pas {$type->getName()}."
                );
                $this->assertNotContains(
                    strtolower($type->getName()),
                    ['array', 'object', 'callable', 'iterable'],
                    "{$classe}::\${$parametre->getName()} ne peut pas etre un {$type->getName()} (ADR-L2-01 : scalaires uniquement)."
                );
            }
        }
    }

    public function test_aucune_classe_devenement_nexpose_un_modele_ou_une_collection(): void
    {
        foreach ($this->classesDEvenements() as $classe) {
            $reflexion = new ReflectionClass($classe);
            $constructeur = $reflexion->getConstructor();

            if ($constructeur === null) {
                continue;
            }

            foreach ($constructeur->getParameters() as $parametre) {
                $type = $parametre->getType();
                $nomType = $type instanceof ReflectionNamedType ? $type->getName() : '';

                // is_a() sur un nom de type SCALAIRE ('int', 'string'...)
                // rend simplement false, sans lever : l'assertion s'execute
                // donc INCONDITIONNELLEMENT et n'est jamais vacueuse, y
                // compris sur les evenements 100% scalaires d'aujourd'hui.
                $this->assertFalse(
                    ($nomType !== '' && class_exists($nomType))
                        && (is_a($nomType, Model::class, true) || is_a($nomType, Collection::class, true)),
                    "{$classe}::\${$parametre->getName()} ne peut pas transporter {$nomType} (ADR-L2-01 : aucun modele Eloquent, aucune collection)."
                );
            }
        }
    }
}
