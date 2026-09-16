<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Activite;
use Modules\Core\Models\AffectationPiste;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use ReflectionClass;
use ReflectionMethod;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L2 § ADR-L2-02, GARDE 2 (monotonie) — seuils_qualite.
 * policies_commerciales_couvertes_par_le_test_de_monotonie = 100. « Pour
 * chaque Policy commerciale ENREGISTREE (Gate::policy()), chaque methode
 * publique, chaque PAIRE de roles parmi les cinq — si decide({r1}) est vrai
 * alors decide({r1, r2}) est vrai, et symetriquement. » C'est le test qui
 * aurait attrape BUG-L1-14 sur N'IMPORTE QUEL couple de roles, pas
 * seulement celui deja mesure (CumulRolesPolicyTest). Contre PostgreSQL
 * REEL (port 5433) : les doublures Mockery ne prouvent pas le cloisonnement.
 */
class MonotonieDesPoliciesCommercialesTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    /** @var list<string> */
    private const ROLES = ['commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe'];

    private Filiale $filialeA;

    private Filiale $filialeB;

    private Equipe $equipeA;

    private Utilisateur $sujet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($groupe)->create();
        $this->filialeB = Filiale::factory()->for($groupe)->create();
        $this->equipeA = Equipe::factory()->for($this->filialeA, 'filiale')->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();

        // ARCHI-L2 § ADR-L2-02 — le SUJET est une identite UNIQUE reutilisee
        // pour les 15 sous-ensembles de roles testes : c'est la MEME
        // personne qui, tour a tour, porte chaque combinaison. filiale_id=A
        // et equipe_id=equipeA sont compatibles avec TOUS les roles,
        // dirigeant_groupe compris (BUG-L1-14 : dg_filiale(A) +
        // dirigeant_groupe(supervise B) sur le MEME compte).
        $this->sujet = Utilisateur::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'equipe_id' => $this->equipeA->getKey(),
        ]);

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $this->sujet->getKey(),
            'filiale_id' => $this->filialeB->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);
    }

    public function test_ajouter_un_role_ne_retire_jamais_un_acces_sur_les_policies_commerciales(): void
    {
        $policiesEnregistrees = $this->policiesCommercialesEnregistrees();

        $this->assertCount(5, $policiesEnregistrees, 'Les CINQ Policies commerciales de L2 doivent etre enregistrees.');

        // Objets et methodes une seule fois (independants du role courant).
        $objetsParPolicy = [];
        $methodesParPolicy = [];

        foreach ($policiesEnregistrees as $modeleClasse => $policyClasse) {
            $objetsParPolicy[$policyClasse] = $this->objetsDeTest($modeleClasse);
            $methodesParPolicy[$policyClasse] = $this->methodesPubliques($policyClasse);
        }

        $decisions = $this->calculerLesDecisions($objetsParPolicy, $methodesParPolicy);
        [$violations, $casExamines] = $this->chercherLesViolationsDeMonotonie($decisions, $methodesParPolicy);

        $this->assertSame([], $violations, "Violation(s) de monotonie de l'octroi :\n".implode("\n", $violations));
        $this->assertGreaterThan(0, $casExamines, 'Aucun cas examine : le test ne verifie rien.');
    }

    /**
     * Une seule passe de 15 syncRoles() (pas une par triple
     * policy/methode/objet) : le sujet est REUTILISE, seul son jeu de roles
     * change, ce qui garde le test rapide malgre sa couverture.
     *
     * @param  array<class-string, array{0: object, 1: object}>  $objetsParPolicy
     * @param  array<class-string, list<ReflectionMethod>>  $methodesParPolicy
     * @return array<string, array<class-string, array<string, array<string, bool>>>> decisions[cle_ensemble][policyClasse][nomMethode][label objet] = bool
     */
    private function calculerLesDecisions(array $objetsParPolicy, array $methodesParPolicy): array
    {
        $decisions = [];

        foreach ($this->sousEnsemblesDeRoles() as $ensemble) {
            $this->sujet->syncRoles($ensemble);
            $instance = Utilisateur::query()->find($this->sujet->getKey());
            $cleEnsemble = implode('+', $ensemble);

            foreach ($methodesParPolicy as $policyClasse => $methodes) {
                [$objetA, $objetB] = $objetsParPolicy[$policyClasse];
                $policy = new $policyClasse;

                foreach ($methodes as $methode) {
                    if ($methode->getNumberOfParameters() >= 2) {
                        $decisions[$cleEnsemble][$policyClasse][$methode->getName()]['A'] = (bool) $methode->invoke($policy, $instance, $objetA);
                        $decisions[$cleEnsemble][$policyClasse][$methode->getName()]['B'] = (bool) $methode->invoke($policy, $instance, $objetB);
                    } else {
                        $decisions[$cleEnsemble][$policyClasse][$methode->getName()]['A'] = (bool) $methode->invoke($policy, $instance);
                    }
                }
            }
        }

        return $decisions;
    }

    /**
     * @param  array<string, array<class-string, array<string, array<string, bool>>>>  $decisions
     * @param  array<class-string, list<ReflectionMethod>>  $methodesParPolicy
     * @return array{0: list<string>, 1: int}
     */
    private function chercherLesViolationsDeMonotonie(array $decisions, array $methodesParPolicy): array
    {
        $violations = [];
        $casExamines = 0;

        foreach ($methodesParPolicy as $policyClasse => $methodes) {
            foreach ($methodes as $methode) {
                $labels = $methode->getNumberOfParameters() >= 2 ? ['A', 'B'] : ['A'];

                foreach ($labels as $label) {
                    [$violationsDeLaMethode, $casDeLaMethode] = $this->comparerLesPairesDeRoles($decisions, $policyClasse, $methode, $label);
                    $violations = [...$violations, ...$violationsDeLaMethode];
                    $casExamines += $casDeLaMethode;
                }
            }
        }

        return [$violations, $casExamines];
    }

    /**
     * @param  array<string, array<class-string, array<string, array<string, bool>>>>  $decisions
     * @return array{0: list<string>, 1: int}
     */
    private function comparerLesPairesDeRoles(array $decisions, string $policyClasse, ReflectionMethod $methode, string $label): array
    {
        $violations = [];
        $casExamines = 0;

        foreach (self::ROLES as $r1) {
            foreach (self::ROLES as $r2) {
                if ($r1 === $r2) {
                    continue;
                }

                $paire = $this->normaliser([$r1, $r2]);
                $casExamines++;

                $decideR1 = $decisions[$r1][$policyClasse][$methode->getName()][$label] ?? false;
                $decidePaire = $decisions[implode('+', $paire)][$policyClasse][$methode->getName()][$label] ?? false;

                if ($decideR1 && ! $decidePaire) {
                    $violations[] = sprintf(
                        '%s::%s() [objet %s] : decide({%s})=true mais decide({%s})=false — un role RETIRE un acces.',
                        $policyClasse,
                        $methode->getName(),
                        $label,
                        $r1,
                        implode(',', $paire),
                    );
                }
            }
        }

        return [$violations, $casExamines];
    }

    /**
     * @return array<class-string, class-string>
     */
    private function policiesCommercialesEnregistrees(): array
    {
        $cibles = [Tiers::class, Contact::class, Piste::class, Activite::class, Devis::class];
        $policies = [];

        foreach (Gate::policies() as $modele => $policy) {
            if (in_array($modele, $cibles, true)) {
                $policies[$modele] = $policy;
            }
        }

        return $policies;
    }

    /**
     * @return list<ReflectionMethod>
     */
    private function methodesPubliques(string $policyClasse): array
    {
        $reflexion = new ReflectionClass($policyClasse);

        return array_values(array_filter(
            $reflexion->getMethods(ReflectionMethod::IS_PUBLIC),
            fn (ReflectionMethod $m): bool => $m->getDeclaringClass()->getName() === $policyClasse && ! $m->isStatic()
        ));
    }

    /**
     * Les 15 sous-ensembles NON VIDES de taille 1 ou 2 parmi les cinq roles
     * (5 singletons + 10 paires) : c'est l'ensemble sur lequel la propriete
     * de monotonie est verifiee.
     *
     * @return list<list<string>>
     */
    private function sousEnsemblesDeRoles(): array
    {
        $ensembles = [];

        foreach (self::ROLES as $role) {
            $ensembles[] = [$role];
        }

        foreach (self::ROLES as $i => $r1) {
            foreach (self::ROLES as $j => $r2) {
                if ($j <= $i) {
                    continue;
                }

                $ensembles[] = [$r1, $r2];
            }
        }

        return $ensembles;
    }

    /**
     * Trie SELON L'ORDRE DE self::ROLES (pas alphabetiquement) : c'est cet
     * ordre qui est utilise pour construire les cles de $decisions dans
     * sousEnsemblesDeRoles(), les deux doivent rester coherents pour que la
     * cle de recherche retrouve la cle de stockage.
     *
     * @param  list<string>  $roles
     * @return list<string>
     */
    private function normaliser(array $roles): array
    {
        $roles = array_values(array_unique($roles));

        usort($roles, fn (string $a, string $b): int => array_search($a, self::ROLES, true) <=> array_search($b, self::ROLES, true));

        return $roles;
    }

    /**
     * @return array{0: object, 1: object}
     */
    private function objetsDeTest(string $modeleClasse): array
    {
        return match ($modeleClasse) {
            Tiers::class => $this->objetsTiers(),
            Contact::class => $this->objetsContact(),
            Piste::class => $this->objetsPiste(),
            Activite::class => $this->objetsActivite(),
            Devis::class => $this->objetsDevis(),
            default => throw new \RuntimeException("Modele non prevu par ce test : {$modeleClasse}"),
        };
    }

    /**
     * @return array{0: Tiers, 1: Tiers}
     */
    private function objetsTiers(): array
    {
        $objetA = Tiers::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'titulaire_id' => $this->sujet->getKey(),
        ]);

        $objetB = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);

        return [$objetA, $objetB];
    }

    /**
     * @return array{0: Contact, 1: Contact}
     */
    private function objetsContact(): array
    {
        [$tiersA, $tiersB] = $this->objetsTiers();

        $objetA = Contact::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'tiers_id' => $tiersA->getKey()]);
        $objetB = Contact::factory()->create(['filiale_id' => $this->filialeB->getKey(), 'tiers_id' => $tiersB->getKey()]);

        return [$objetA, $objetB];
    }

    /**
     * @return array{0: Piste, 1: Piste}
     */
    private function objetsPiste(): array
    {
        $objetA = Piste::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'porteur_id' => $this->sujet->getKey(),
        ]);

        AffectationPiste::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'piste_id' => $objetA->getKey(),
            'utilisateur_id' => $this->sujet->getKey(),
            'role' => 'porteur',
            'attribue_par' => $this->sujet->getKey(),
        ]);

        $autrePorteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $objetB = Piste::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'porteur_id' => $autrePorteur->getKey(),
        ]);

        return [$objetA, $objetB];
    }

    /**
     * @return array{0: Activite, 1: Activite}
     */
    private function objetsActivite(): array
    {
        [$tiersA, $tiersB] = $this->objetsTiers();
        $type = TypeActivite::factory()->for($this->filialeA, 'filiale')->create();

        $objetA = Activite::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiersA->getKey(),
            'type_activite_id' => $type->getKey(),
            'auteur_id' => $this->sujet->getKey(),
        ]);

        $typeB = TypeActivite::factory()->for($this->filialeB, 'filiale')->create();
        $autreAuteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $objetB = Activite::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'tiers_id' => $tiersB->getKey(),
            'type_activite_id' => $typeB->getKey(),
            'auteur_id' => $autreAuteur->getKey(),
        ]);

        return [$objetA, $objetB];
    }

    /**
     * @return array{0: Devis, 1: Devis}
     */
    private function objetsDevis(): array
    {
        [$pisteA, $pisteB] = $this->objetsPiste();

        $objetA = Devis::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'piste_id' => $pisteA->getKey()]);
        $objetB = Devis::factory()->create(['filiale_id' => $this->filialeB->getKey(), 'piste_id' => $pisteB->getKey()]);

        return [$objetA, $objetB];
    }
}
