<?php

namespace Tests\Feature\Core;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\ActivitePolicy;
use Modules\Core\Policies\ContactPolicy;
use Modules\Core\Policies\DevisPolicy;
use Modules\Core\Policies\PistePolicy;
use Modules\Core\Policies\TiersPolicy;
use ReflectionClass;
use ReflectionMethod;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L2 § ADR-L2-06 — RG-22. CA-40 : « aucune suppression physique »,
 * verifiee par les QUATRE gardes executables imposees (pas une consigne,
 * des commandes).
 */
class NonSuppressionPhysiqueTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    /** @var list<string> */
    private const ROLES = ['commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe'];

    /**
     * @var array<class-string, class-string>
     */
    private const ENTITES_PROTEGEES = [
        Tiers::class => TiersPolicy::class,
        Contact::class => ContactPolicy::class,
        Piste::class => PistePolicy::class,
        Activite::class => ActivitePolicy::class,
        Devis::class => DevisPolicy::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    /**
     * GARDE (1) — aucune methode delete/forceDelete/restore/supprimer dans
     * les cinq Policies commerciales.
     */
    public function test_aucune_methode_de_suppression_dans_les_policies_commerciales(): void
    {
        $violations = [];

        foreach (self::ENTITES_PROTEGEES as $policyClasse) {
            $reflexion = new ReflectionClass($policyClasse);

            foreach ($reflexion->getMethods(ReflectionMethod::IS_PUBLIC) as $methode) {
                $nom = strtolower($methode->getName());

                if (str_contains($nom, 'delete') || str_contains($nom, 'supprimer') || $nom === 'restore') {
                    $violations[] = "{$policyClasse}::{$methode->getName()}()";
                }
            }
        }

        $this->assertSame([], $violations, "Methode(s) de suppression trouvee(s) :\n".implode("\n", $violations));
    }

    /**
     * GARDE (1) bis — Gate::allows('delete', $modele) rend FALSE pour les
     * CINQ roles, sur les CINQ entites : Laravel refuse par defaut une
     * capacite dont la Policy n'a pas de methode, desormais TESTE.
     */
    public function test_gate_allows_delete_rend_toujours_faux_pour_tous_les_roles(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        foreach (self::ENTITES_PROTEGEES as $modeleClasse => $policyClasse) {
            $objet = $this->instancierUnObjet($modeleClasse, $filiale);

            foreach (self::ROLES as $role) {
                $utilisateur = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
                $utilisateur->assignRole($role);

                $this->assertFalse(
                    Gate::forUser($utilisateur)->allows('delete', $objet),
                    "{$modeleClasse} : delete() doit etre refuse pour le role {$role}."
                );
            }
        }
    }

    /**
     * GARDE (2) — aucune route DELETE sur les cinq prefixes (aucun
     * controleur/route n'existe encore dans ce lot : la table de routage
     * est donc VIDE sur ces prefixes, ce qui satisfait deja la garde et la
     * fera echouer au premier ajout non conforme).
     */
    public function test_aucune_route_delete_sur_les_cinq_prefixes(): void
    {
        $prefixes = ['tiers', 'contacts', 'pistes', 'activites', 'devis'];
        $violations = [];

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if (! in_array('DELETE', $route->methods(), true)) {
                continue;
            }

            foreach ($prefixes as $prefixe) {
                if (str_starts_with(ltrim($route->uri(), '/'), $prefixe)) {
                    $violations[] = $route->uri();
                }
            }
        }

        $this->assertSame([], $violations, "Route(s) DELETE trouvee(s) :\n".implode("\n", $violations));
    }

    /**
     * GARDE (3) — aucun modele de Modules/Core/Models n'utilise SoftDeletes.
     */
    public function test_aucun_modele_core_nutilise_softdeletes(): void
    {
        $racine = dirname(__DIR__, 3);
        $violations = [];
        $examines = 0;

        foreach (glob($racine.'/app/Modules/Core/Models/*.php') ?: [] as $fichier) {
            $classe = 'Modules\\Core\\Models\\'.basename($fichier, '.php');

            if (! class_exists($classe)) {
                continue;
            }

            $examines++;

            // Reflexion sur les traits REELLEMENT utilises (pas une
            // recherche textuelle, qui prendrait pour argent comptant la
            // mention « Aucun SoftDeletes » dans les docblocs de ces
            // memes modeles).
            if (in_array(SoftDeletes::class, class_uses_recursive($classe), true)) {
                $violations[] = basename($fichier);
            }
        }

        $this->assertSame([], $violations, "Modele(s) utilisant SoftDeletes :\n".implode("\n", $violations));
        $this->assertGreaterThan(0, $examines, 'Aucun modele examine : le test ne verifie rien.');
    }

    /**
     * GARDE (4) — aucune FK ON DELETE CASCADE ni SET NULL pointant vers
     * core.piste, core.activite, core.devis, core.tiers. Lu dans
     * information_schema, contre PostgreSQL REEL (le chemin de suppression
     * qu'aucune des trois autres gardes ne voit).
     */
    public function test_aucune_fk_cascadante_vers_les_entites_protegees(): void
    {
        $lignes = DB::select(<<<'SQL'
            SELECT
                tc.table_schema AS schema_source,
                tc.table_name AS table_source,
                ccu.table_schema AS schema_cible,
                ccu.table_name AS table_cible,
                rc.delete_rule
            FROM information_schema.table_constraints tc
            JOIN information_schema.referential_constraints rc
                ON rc.constraint_name = tc.constraint_name
                AND rc.constraint_schema = tc.table_schema
            JOIN information_schema.constraint_column_usage ccu
                ON ccu.constraint_name = tc.constraint_name
                AND ccu.constraint_schema = tc.table_schema
            WHERE tc.constraint_type = 'FOREIGN KEY'
                AND ccu.table_schema = 'core'
                AND ccu.table_name IN ('piste', 'activite', 'devis', 'tiers')
                AND rc.delete_rule IN ('CASCADE', 'SET NULL')
        SQL);

        $violations = array_map(
            fn (object $ligne): string => "{$ligne->schema_source}.{$ligne->table_source} -> {$ligne->schema_cible}.{$ligne->table_cible} ({$ligne->delete_rule})",
            $lignes
        );

        $this->assertSame([], $violations, "FK cascadante(s) vers une entite protegee :\n".implode("\n", $violations));
    }

    private function instancierUnObjet(string $modeleClasse, Filiale $filiale): object
    {
        return match ($modeleClasse) {
            Tiers::class => Tiers::factory()->create(['filiale_id' => $filiale->getKey()]),
            Contact::class => Contact::factory()->create(['filiale_id' => $filiale->getKey()]),
            Piste::class => Piste::factory()->create(['filiale_id' => $filiale->getKey()]),
            Activite::class => Activite::factory()->create(['filiale_id' => $filiale->getKey()]),
            Devis::class => Devis::factory()->create(['filiale_id' => $filiale->getKey()]),
            default => throw new \RuntimeException("Modele non prevu par ce test : {$modeleClasse}"),
        };
    }
}
