<?php

namespace Tests\Feature\Suivi\Policies;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\AffectationPiste;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\FonctionDecisionnelle;
use Modules\Core\Models\Groupe;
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
 * ARCHI-L3 § ADR-L3-06 — exercice des methodes viewAny/create/update/
 * reaffecter/decider des cinq Policies de L3, sur CHAQUE branche de role
 * (octroi ET refus), en complement des preuves de monotonie/discriminant
 * (CumulRolesSuiviPolicyTest, DiscriminantSuiviPolicyTest).
 */
class PolicyMethodesSuiviTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filiale;

    private Utilisateur $commercial;

    private Utilisateur $responsable;

    private Utilisateur $dgFiliale;

    private Utilisateur $dirigeantGroupe;

    private Utilisateur $adminGroupe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $equipe = Equipe::factory()->for($this->filiale, 'filiale')->create();

        $this->commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipe->getKey()]);
        $this->commercial->assignRole('commercial');

        $this->responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipe->getKey()]);
        $this->responsable->assignRole('responsable_commercial');

        $this->dgFiliale = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->dgFiliale->assignRole('dg_filiale');

        $this->dirigeantGroupe = Utilisateur::factory()->compteGroupe()->create();
        $this->dirigeantGroupe->assignRole('dirigeant_groupe');

        $this->adminGroupe = Utilisateur::factory()->compteGroupe()->create();
        $this->adminGroupe->assignRole('admin_groupe');
    }

    public function test_affectationcompte_viewany_create_update_reaffecter(): void
    {
        $policy = new AffectationComptePolicy;

        foreach ([$this->commercial, $this->responsable, $this->dgFiliale, $this->dirigeantGroupe, $this->adminGroupe] as $utilisateur) {
            $this->assertTrue($policy->viewAny($utilisateur));
        }

        $this->assertTrue($policy->create($this->responsable));
        $this->assertTrue($policy->create($this->dgFiliale));
        $this->assertFalse($policy->create($this->commercial));
        $this->assertFalse($policy->create($this->dirigeantGroupe));
        $this->assertFalse($policy->create($this->adminGroupe));

        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $affectation = AffectationCompte::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'commercial_id' => $this->commercial->getKey(),
        ]);

        $this->assertTrue($policy->update($this->commercial, $affectation));
        $this->assertTrue($policy->update($this->responsable, $affectation));
        $this->assertTrue($policy->update($this->dgFiliale, $affectation));
        $this->assertFalse($policy->update($this->adminGroupe, $affectation));

        $this->assertTrue($policy->reaffecter($this->responsable, $affectation));
        $this->assertTrue($policy->reaffecter($this->dgFiliale, $affectation));
        $this->assertFalse($policy->reaffecter($this->commercial, $affectation), 'Reaffecter est un pouvoir de l\'encadrement (ADR-L3-05).');
        $this->assertFalse($policy->reaffecter($this->adminGroupe, $affectation));
    }

    public function test_demandeattribution_viewany_create_decider(): void
    {
        $policy = new DemandeAttributionPolicy;

        foreach ([$this->commercial, $this->responsable, $this->dgFiliale, $this->dirigeantGroupe, $this->adminGroupe] as $utilisateur) {
            $this->assertTrue($policy->viewAny($utilisateur));
        }

        $this->assertTrue($policy->create($this->commercial));
        $this->assertTrue($policy->create($this->responsable));
        $this->assertTrue($policy->create($this->dgFiliale));
        $this->assertFalse($policy->create($this->dirigeantGroupe));
        $this->assertFalse($policy->create($this->adminGroupe));

        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $demande = DemandeAttribution::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'demandeur_id' => $this->commercial->getKey(),
        ]);

        $this->assertTrue($policy->decider($this->responsable, $demande));
        $this->assertTrue($policy->decider($this->dgFiliale, $demande));
        $this->assertFalse($policy->decider($this->commercial, $demande));
        $this->assertFalse($policy->decider($this->adminGroupe, $demande));
    }

    public function test_spectrepolicy_update_sur_spectre_piste(): void
    {
        $policy = new SpectrePolicy;

        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $this->commercial->getKey(),
        ]);
        AffectationPiste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'utilisateur_id' => $this->commercial->getKey(),
            'role' => 'porteur',
            'attribue_par' => $this->dgFiliale->getKey(),
        ]);
        $fonction = FonctionDecisionnelle::factory()->for($this->filiale, 'filiale')->create();
        $spectre = SpectrePiste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
        ]);

        $this->assertTrue($policy->update($this->commercial, $spectre));
        $this->assertTrue($policy->update($this->responsable, $spectre));
        $this->assertTrue($policy->update($this->dgFiliale, $spectre));
        $this->assertFalse($policy->update($this->adminGroupe, $spectre), 'admin_groupe ne voit aucun contenu commercial (CA-19).');

        $autrePorteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $autrePiste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $autrePorteur->getKey(),
        ]);
        $spectreAutrePiste = SpectrePiste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $autrePiste->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
        ]);

        $this->assertFalse($policy->update($this->commercial, $spectreAutrePiste), 'Un commercial hors piste ne modifie pas le spectre.');
    }

    public function test_actionsuivi_viewany_create_update(): void
    {
        $policy = new ActionSuiviPolicy;

        foreach ([$this->commercial, $this->responsable, $this->dgFiliale, $this->dirigeantGroupe, $this->adminGroupe] as $utilisateur) {
            $this->assertTrue($policy->viewAny($utilisateur));
        }

        $this->assertTrue($policy->create($this->commercial));
        $this->assertTrue($policy->create($this->responsable));
        $this->assertTrue($policy->create($this->dgFiliale));
        $this->assertFalse($policy->create($this->dirigeantGroupe));
        $this->assertFalse($policy->create($this->adminGroupe));

        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $this->commercial->getKey(),
        ]);
        $action = ActionSuivi::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'responsable_id' => $this->commercial->getKey(),
        ]);

        $this->assertTrue($policy->update($this->commercial, $action));
        $this->assertTrue($policy->update($this->responsable, $action));
        $this->assertTrue($policy->update($this->dgFiliale, $action));
        $this->assertFalse($policy->update($this->adminGroupe, $action));
    }

    public function test_solutionexistante_viewany_create_update(): void
    {
        $policy = new SolutionExistantePolicy;

        foreach ([$this->commercial, $this->responsable, $this->dgFiliale, $this->dirigeantGroupe, $this->adminGroupe] as $utilisateur) {
            $this->assertTrue($policy->viewAny($utilisateur));
        }

        $this->assertTrue($policy->create($this->commercial));
        $this->assertTrue($policy->create($this->responsable));
        $this->assertTrue($policy->create($this->dgFiliale));
        $this->assertFalse($policy->create($this->dirigeantGroupe));
        $this->assertFalse($policy->create($this->adminGroupe));

        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        AffectationCompte::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'commercial_id' => $this->commercial->getKey(),
        ]);
        $solution = SolutionExistante::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $tiers->getKey()]);

        $this->assertTrue($policy->update($this->commercial, $solution));
        $this->assertTrue($policy->update($this->responsable, $solution));
        $this->assertTrue($policy->update($this->dgFiliale, $solution));
        $this->assertFalse($policy->update($this->adminGroupe, $solution));
    }
}
