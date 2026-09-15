<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\OrigineContact;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * CA-22, BUG-10 — cloisonnement prouve sur base PostgreSQL REELLE
 * (RefreshDatabase), AUCUNE doublure Mockery. Les modeles metier de core
 * existent enfin (lot L1) : cette dette de L0 est soldee ici pour le
 * perimetre des SERVICES/MODELES (pas de controleur, mission S4p_b).
 *
 * NOM DELIBEREMENT DIFFERENT de tests/Feature/Core/CloisonnementFilialeReelTest.php
 * — ce nom exact est RESERVE par ARCHI-L1 § livrables_attendus_de_dev_backend
 * .S4p_c_requests_controleurs_resources_tests_fonctionnels a la mission
 * suivante (preuve HTTP complete sur les vraies routes). Ne pas le reutiliser
 * ici evite toute collision ou ecrasement silencieux quand S4p_c le creera.
 */
class CloisonnementFilialeServiceTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    public function test_le_commercial_de_a_ne_voit_aucune_ligne_de_b(): void
    {
        [$filialeA, $filialeB, $commercialA] = $this->jeuDeDonnees();

        $this->actingAs($commercialA, 'sanctum');

        $origines = OrigineContact::query()->pluck('filiale_id')->all();

        $this->assertNotEmpty($origines);
        $this->assertTrue(collect($origines)->every(fn ($id) => $id === $filialeA->getKey()));
        $this->assertNotContains($filialeB->getKey(), $origines);
    }

    // CONTRE-EPREUVE OBLIGATOIRE (ARCHI-L1) : les lignes de B existent bel
    // et bien en base, physiquement — un test qui ne renverrait rien
    // passerait aussi bien qu'un test qui cloisonne vraiment.
    public function test_contre_epreuve_les_lignes_hors_scope_existent_bien_en_base(): void
    {
        [$filialeA, $filialeB, $commercialA] = $this->jeuDeDonnees();

        $this->actingAs($commercialA, 'sanctum');

        $visibles = OrigineContact::query()->count();

        // Requete DB brute, hors contexte utilisateur : contexte systeme,
        // volontairement non filtree, pour prouver que des lignes existent
        // au-dela de ce que la requete cloisonnee rend.
        $total = DB::connection()->table('core.origine_contact')->count();

        $this->assertGreaterThan($visibles, $total);
    }

    public function test_creation_sans_filiale_id_explicite_atterrit_dans_la_filiale_du_createur(): void
    {
        [$filialeA, $filialeB, $commercialA] = $this->jeuDeDonnees();

        $this->actingAs($commercialA, 'sanctum');

        $ligne = OrigineContact::query()->create(['libelle' => 'Salon professionnel', 'ordre' => 1]);

        $this->assertSame($filialeA->getKey(), $ligne->filiale_id);
    }

    // Cas limite n.1 SPEC-L1 : compte groupe (filiale_id NULL) — le scope ne
    // doit jamais filtrer sur NULL. admin_groupe voit les DEUX filiales.
    public function test_compte_groupe_nest_pas_filtre_sur_null(): void
    {
        [$filialeA, $filialeB] = $this->jeuDeDonnees(sansCommercial: true);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $this->actingAs($admin, 'sanctum');

        $filiales = OrigineContact::query()->pluck('filiale_id')->unique()->sort()->values()->all();

        $this->assertSame(
            collect([$filialeA->getKey(), $filialeB->getKey()])->sort()->values()->all(),
            $filiales
        );
    }

    // Cas limite n.4 SPEC-L1 : contexte console (aucun utilisateur
    // authentifie) — aucun filtre applique, rien ne plante.
    public function test_contexte_console_napplique_aucun_filtre_et_ne_plante_pas(): void
    {
        $this->jeuDeDonnees();

        $total = OrigineContact::query()->count();
        $totalBrut = DB::connection()->table('core.origine_contact')->count();

        $this->assertSame($totalBrut, $total);
    }

    // Defaut deja corrige en L0 : un responsable commercial SANS equipe ne
    // doit pas voir toutes les equipes.
    public function test_responsable_commercial_sans_equipe_ne_voit_aucune_equipe(): void
    {
        [$filialeA] = $this->jeuDeDonnees();
        Equipe::factory()->for($filialeA, 'filiale')->create();

        $responsable = Utilisateur::factory()->for($filialeA, 'filiale')->create(['equipe_id' => null]);
        $responsable->assignRole('responsable_commercial');

        $this->actingAs($responsable, 'sanctum');

        $this->assertSame(0, Utilisateur::visiblesPar($responsable)->count());
    }

    /**
     * @return array{0: Filiale, 1: Filiale, 2?: Utilisateur}
     */
    private function jeuDeDonnees(bool $sansCommercial = false): array
    {
        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        OrigineContact::factory()->for($filialeA, 'filiale')->count(2)->create();
        OrigineContact::factory()->for($filialeB, 'filiale')->count(3)->create();

        if ($sansCommercial) {
            return [$filialeA, $filialeB];
        }

        $commercialA = Utilisateur::factory()->for($filialeA, 'filiale')->create();
        $commercialA->assignRole('commercial');

        return [$filialeA, $filialeB, $commercialA];
    }
}
