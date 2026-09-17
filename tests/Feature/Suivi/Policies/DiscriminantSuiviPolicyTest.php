<?php

namespace Tests\Feature\Suivi\Policies;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\AffectationCompte;
use Modules\Suivi\Policies\AffectationComptePolicy;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L3 § ADR-L3-06, conventions.strategie_tests.test_discriminant_par_policy
 * — « Compte cumulant admin_groupe ET dirigeant_groupe, perimetre_supervision
 * = [filiale A] seule, un objet en A et un en B. Attendu true sur A, FALSE
 * sur B. Miroir obligatoire : admin_groupe SEUL obtient false sur A comme
 * sur B. » Reprise du patron de tests/Feature/Core/
 * DiscriminantPoliciesCommercialesTest.php, sur une Policy de L3.
 */
class DiscriminantSuiviPolicyTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    public function test_affectationcompte_cumul_voit_a_pas_b_et_admin_seul_ne_voit_rien(): void
    {
        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $cumule = Utilisateur::factory()->compteGroupe()->create();
        $cumule->assignRole(['admin_groupe', 'dirigeant_groupe']);

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $cumule->getKey(),
            'filiale_id' => $filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $adminSeul = Utilisateur::factory()->compteGroupe()->create();
        $adminSeul->assignRole('admin_groupe');

        $tiersA = Tiers::factory()->create(['filiale_id' => $filialeA->getKey()]);
        $tiersB = Tiers::factory()->create(['filiale_id' => $filialeB->getKey()]);
        $commercialA = Utilisateur::factory()->create(['filiale_id' => $filialeA->getKey()]);
        $commercialB = Utilisateur::factory()->create(['filiale_id' => $filialeB->getKey()]);

        $affectationA = AffectationCompte::factory()->create([
            'filiale_id' => $filialeA->getKey(),
            'tiers_id' => $tiersA->getKey(),
            'commercial_id' => $commercialA->getKey(),
        ]);
        $affectationB = AffectationCompte::factory()->create([
            'filiale_id' => $filialeB->getKey(),
            'tiers_id' => $tiersB->getKey(),
            'commercial_id' => $commercialB->getKey(),
        ]);

        $policy = new AffectationComptePolicy;

        $this->assertTrue($policy->view($cumule, $affectationA));
        $this->assertFalse($policy->view($cumule, $affectationB));
        $this->assertFalse($policy->view($adminSeul, $affectationA));
        $this->assertFalse($policy->view($adminSeul, $affectationB));
    }
}
