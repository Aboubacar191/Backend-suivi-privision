<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\FonctionDecisionnelle;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\MotifPerte;
use Modules\Core\Models\OrigineContact;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L1-ADDENDUM, ADR-L1-12 point (4), conventions.strategie_tests
 * .test_d_architecture_3 — generalisation de la sonde par substitution que
 * l'ingenieur-qa avait ecrite pour PerimetreSupervisionPolicy
 * (storage/app/qa-l1/C5-SONDE-POLICY.txt) : « toute Policy enregistree par
 * Gate::policy() est ATTEINTE par au moins un authorize() au travers d'une
 * route reelle ». Sans ce filet, le prochain doublon (une Policy bien
 * nommee, jamais branchee) passe une suite verte exactement comme
 * PerimetreSupervisionPolicy l'a fait.
 *
 * Chaque Policy enregistree dans Modules\Core\CoreServiceProvider est
 * substituee par une doublure qui REFUSE TOUT et compte ses appels ; la
 * route representative associee est rejouee ; le test exige que la
 * doublure ait recu au moins un appel (donc que la reponse HTTP change de
 * statut par rapport au comportement normal).
 *
 * EXCLUSION DOCUMENTEE, PAS CORRIGEE ICI (hors perimetre de cet addendum,
 * qui ne nomme que PerimetreSupervisionPolicy) : Modules\Core\Models\Groupe
 * -> Modules\Core\Policies\GroupePolicy est enregistree mais n'est ATTEINTE
 * par AUCUNE route de L1 (aucun controleur n'appelle jamais
 * authorize(..., Groupe::class) ou authorize(..., $groupe) — verifie par
 * grep sur app/Modules/Core/Http/Controllers). C'est exactement la
 * categorie de risque que ce test existe pour reveler ; elle est signalee
 * au tech-lead (rapport de livraison) plutot que tranchee unilateralement
 * ici, GroupePolicy n'etant pas nommee par ADR-L1-12.
 */
class PolicyReellementAtteinteTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    protected function tearDown(): void
    {
        DoublurePolicyRefuseTout::$appels = [];

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{0: class-string, 1: string}>
     */
    public static function policiesEtRoutesRepresentatives(): iterable
    {
        yield 'Filiale (viewAny)' => [Filiale::class, 'filiale'];
        yield 'Equipe (viewAny)' => [Equipe::class, 'equipe'];
        yield 'Utilisateur (viewAny)' => [Utilisateur::class, 'utilisateur'];
        yield 'ModuleFiliale (view)' => [ModuleFiliale::class, 'module_filiale'];
        yield 'OrigineContact (viewAny, ReferentielPolicy)' => [OrigineContact::class, 'origines-contact'];
        yield 'FonctionDecisionnelle (viewAny, ReferentielPolicy)' => [FonctionDecisionnelle::class, 'fonctions-decisionnelles'];
        yield 'CategorieSolution (viewAny, ReferentielPolicy)' => [CategorieSolution::class, 'categories-solution'];
        yield 'MotifPerte (viewAny, ReferentielPolicy)' => [MotifPerte::class, 'motifs-perte'];
        yield 'TypeActivite (viewAny, ReferentielPolicy)' => [TypeActivite::class, 'types-activite'];
    }

    #[DataProvider('policiesEtRoutesRepresentatives')]
    public function test_la_policy_enregistree_est_atteinte_par_une_route_reelle(string $modele, string $cas): void
    {
        DoublurePolicyRefuseTout::$appels = [];

        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        Gate::policy($modele, DoublurePolicyRefuseTout::class);

        $route = match ($cas) {
            'filiale' => '/api/v1/filiales',
            'equipe' => '/api/v1/equipes',
            'utilisateur' => '/api/v1/utilisateurs',
            'module_filiale' => '/api/v1/filiales/'.$filiale->getKey().'/modules',
            default => '/api/v1/referentiels/'.$cas,
        };

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson($route);
        Auth::forgetGuards();

        $this->assertNotEmpty(
            DoublurePolicyRefuseTout::$appels,
            "La doublure de {$modele} n'a recu AUCUN appel via {$route} : cette Policy est enregistree mais jamais atteinte (meme defaut que PerimetreSupervisionPolicy, ADR-L1-12)."
        );
        $this->assertSame(403, $reponse->status(), 'La doublure refuse tout : la route doit refleter ce refus (403).');
    }
}

/**
 * Doublure de sonde generique : refuse TOUT et enregistre le nom de chaque
 * methode de Policy appelee, quelle que soit la Policy substituee.
 */
class DoublurePolicyRefuseTout
{
    /** @var list<string> */
    public static array $appels = [];

    /**
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $name, array $arguments): bool
    {
        self::$appels[] = $name;

        return false;
    }
}
