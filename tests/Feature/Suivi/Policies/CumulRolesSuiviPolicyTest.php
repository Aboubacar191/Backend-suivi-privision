<?php

namespace Tests\Feature\Suivi\Policies;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\FonctionDecisionnelle;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\ActionSuivi;
use Modules\Suivi\Models\AffectationCompte;
use Modules\Suivi\Models\DemandeAttribution;
use Modules\Suivi\Models\SolutionExistante;
use Modules\Suivi\Models\SpectrePiste;
use Modules\Suivi\Policies\ActionSuiviPolicy;
use Modules\Suivi\Policies\AffectationComptePolicy;
use Modules\Suivi\Policies\DemandeAttributionPolicy;
use Modules\Suivi\Policies\SolutionExistantePolicy;
use Modules\Suivi\Policies\SpectrePolicy;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L3 § dette_assumee (BUG-L1-15, en correction) — « exiger au moins
 * UNE preuve par injection de defaut sur une Policy de L3, comme l'a fait
 * CumulRolesPolicyTest. » Reprise du MEME scenario que
 * tests/Feature/Core/CumulRolesPolicyTest.php (BUG-L1-14 : un `return`
 * anticipe empechait dg_filiale(A) + dirigeant_groupe(supervise B) d'
 * atteindre la branche qui l'aurait accepte), applique aux CINQ Policies de
 * L3.
 */
class CumulRolesSuiviPolicyTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Utilisateur $cumule;

    private Filiale $filialeA;

    private Filiale $filialeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($groupe)->create();
        $this->filialeB = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        // dg_filiale sur A.
        $this->cumule = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $this->cumule->assignRole(['dg_filiale', 'dirigeant_groupe']);

        // dirigeant_groupe : supervise B (et seulement B), pas A.
        PerimetreSupervision::query()->create([
            'utilisateur_id' => $this->cumule->getKey(),
            'filiale_id' => $this->filialeB->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);
    }

    public function test_cumul_dg_filiale_et_dirigeant_groupe_voit_laffectation_de_la_filiale_supervisee(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $affectation = AffectationCompte::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'tiers_id' => $tiers->getKey(),
            'commercial_id' => $commercial->getKey(),
        ]);

        $this->assertTrue(
            (new AffectationComptePolicy)->view($this->cumule, $affectation),
            'dg_filiale(A) + dirigeant_groupe(supervise B) doit voir l\'affectation de B.'
        );
    }

    public function test_cumul_dg_filiale_et_dirigeant_groupe_voit_la_demande_de_la_filiale_supervisee(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $demandeur = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $demande = DemandeAttribution::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'tiers_id' => $tiers->getKey(),
            'demandeur_id' => $demandeur->getKey(),
        ]);

        $this->assertTrue(
            (new DemandeAttributionPolicy)->view($this->cumule, $demande),
            'dg_filiale(A) + dirigeant_groupe(supervise B) doit voir la demande de B.'
        );
    }

    public function test_cumul_dg_filiale_et_dirigeant_groupe_voit_le_spectre_de_piste_de_la_filiale_supervisee(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $porteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $porteur->getKey(),
        ]);
        $fonction = FonctionDecisionnelle::factory()->for($this->filialeB, 'filiale')->create();
        $spectre = SpectrePiste::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'piste_id' => $piste->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
        ]);

        $this->assertTrue(
            (new SpectrePolicy)->view($this->cumule, $spectre),
            'dg_filiale(A) + dirigeant_groupe(supervise B) doit voir le spectre de piste de B.'
        );
    }

    public function test_cumul_dg_filiale_et_dirigeant_groupe_voit_laction_de_la_filiale_supervisee(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $porteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $porteur->getKey(),
        ]);
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $action = ActionSuivi::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'piste_id' => $piste->getKey(),
            'responsable_id' => $responsable->getKey(),
        ]);

        $this->assertTrue(
            (new ActionSuiviPolicy)->view($this->cumule, $action),
            'dg_filiale(A) + dirigeant_groupe(supervise B) doit voir l\'action de B.'
        );
    }

    public function test_cumul_dg_filiale_et_dirigeant_groupe_voit_la_solution_de_la_filiale_supervisee(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $solution = SolutionExistante::factory()->create(['filiale_id' => $this->filialeB->getKey(), 'tiers_id' => $tiers->getKey()]);

        $this->assertTrue(
            (new SolutionExistantePolicy)->view($this->cumule, $solution),
            'dg_filiale(A) + dirigeant_groupe(supervise B) doit voir la solution de B.'
        );
    }
}
