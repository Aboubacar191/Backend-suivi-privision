<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\ActivitePolicy;
use Modules\Core\Policies\ContactPolicy;
use Modules\Core\Policies\DevisPolicy;
use Modules\Core\Policies\PistePolicy;
use Modules\Core\Policies\TiersPolicy;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L2 § ADR-L2-02, conventions.strategie_tests.test_discriminant_par_policy
 * — seuils_qualite.policies_commerciales_couvertes_par_un_test_de_cumul = 100.
 * « Compte cumulant admin_groupe ET dirigeant_groupe, perimetre_supervision
 * = [filiale A] seule, un objet en A et un en B. Attendu true sur A, FALSE
 * sur B. Miroir obligatoire : admin_groupe SEUL obtient false sur A comme
 * sur B. » Le premier cas echoue si l'on ecrit un return anticipe (CA-42),
 * le second si l'on oublie l'ensemble vide (CA-19/CA-41).
 */
class DiscriminantPoliciesCommercialesTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filialeA;

    private Filiale $filialeB;

    private Utilisateur $cumule;

    private Utilisateur $adminSeul;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($groupe)->create();
        $this->filialeB = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $this->cumule = Utilisateur::factory()->compteGroupe()->create();
        $this->cumule->assignRole(['admin_groupe', 'dirigeant_groupe']);

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $this->cumule->getKey(),
            'filiale_id' => $this->filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $this->adminSeul = Utilisateur::factory()->compteGroupe()->create();
        $this->adminSeul->assignRole('admin_groupe');
    }

    public function test_tiers_cumul_voit_a_pas_b_et_admin_seul_ne_voit_rien(): void
    {
        $tiersA = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $tiersB = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);

        $policy = new TiersPolicy;

        $this->assertTrue($policy->view($this->cumule, $tiersA));
        $this->assertFalse($policy->view($this->cumule, $tiersB));
        $this->assertFalse($policy->view($this->adminSeul, $tiersA));
        $this->assertFalse($policy->view($this->adminSeul, $tiersB));
    }

    public function test_contact_cumul_voit_a_pas_b_et_admin_seul_ne_voit_rien(): void
    {
        $tiersA = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $tiersB = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $contactA = Contact::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'tiers_id' => $tiersA->getKey()]);
        $contactB = Contact::factory()->create(['filiale_id' => $this->filialeB->getKey(), 'tiers_id' => $tiersB->getKey()]);

        $policy = new ContactPolicy;

        $this->assertTrue($policy->view($this->cumule, $contactA));
        $this->assertFalse($policy->view($this->cumule, $contactB));
        $this->assertFalse($policy->view($this->adminSeul, $contactA));
        $this->assertFalse($policy->view($this->adminSeul, $contactB));
    }

    public function test_piste_cumul_voit_a_pas_b_et_admin_seul_ne_voit_rien(): void
    {
        $porteurA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $porteurB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $pisteA = Piste::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'porteur_id' => $porteurA->getKey()]);
        $pisteB = Piste::factory()->create(['filiale_id' => $this->filialeB->getKey(), 'porteur_id' => $porteurB->getKey()]);

        $policy = new PistePolicy;

        $this->assertTrue($policy->view($this->cumule, $pisteA));
        $this->assertFalse($policy->view($this->cumule, $pisteB));
        $this->assertFalse($policy->view($this->adminSeul, $pisteA));
        $this->assertFalse($policy->view($this->adminSeul, $pisteB));
    }

    public function test_activite_cumul_voit_a_pas_b_et_admin_seul_ne_voit_rien(): void
    {
        $tiersA = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $tiersB = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $typeA = TypeActivite::factory()->for($this->filialeA, 'filiale')->create();
        $typeB = TypeActivite::factory()->for($this->filialeB, 'filiale')->create();
        $auteurA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $auteurB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);

        $activiteA = Activite::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiersA->getKey(),
            'type_activite_id' => $typeA->getKey(),
            'auteur_id' => $auteurA->getKey(),
        ]);
        $activiteB = Activite::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'tiers_id' => $tiersB->getKey(),
            'type_activite_id' => $typeB->getKey(),
            'auteur_id' => $auteurB->getKey(),
        ]);

        $policy = new ActivitePolicy;

        $this->assertTrue($policy->view($this->cumule, $activiteA));
        $this->assertFalse($policy->view($this->cumule, $activiteB));
        $this->assertFalse($policy->view($this->adminSeul, $activiteA));
        $this->assertFalse($policy->view($this->adminSeul, $activiteB));
    }

    public function test_devis_cumul_voit_a_pas_b_et_admin_seul_ne_voit_rien(): void
    {
        $porteurA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $porteurB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $pisteA = Piste::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'porteur_id' => $porteurA->getKey()]);
        $pisteB = Piste::factory()->create(['filiale_id' => $this->filialeB->getKey(), 'porteur_id' => $porteurB->getKey()]);
        $devisA = Devis::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'piste_id' => $pisteA->getKey()]);
        $devisB = Devis::factory()->create(['filiale_id' => $this->filialeB->getKey(), 'piste_id' => $pisteB->getKey()]);

        $policy = new DevisPolicy;

        $this->assertTrue($policy->view($this->cumule, $devisA));
        $this->assertFalse($policy->view($this->cumule, $devisB));
        $this->assertFalse($policy->view($this->adminSeul, $devisA));
        $this->assertFalse($policy->view($this->adminSeul, $devisB));
    }
}
