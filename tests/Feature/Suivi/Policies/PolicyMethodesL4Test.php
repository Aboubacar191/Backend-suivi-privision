<?php

namespace Tests\Feature\Suivi\Policies;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\Article;
use Modules\Suivi\Models\ModeleDevis;
use Modules\Suivi\Models\ValidationDevis;
use Modules\Suivi\Policies\ArticlePolicy;
use Modules\Suivi\Policies\LigneDevisPolicy;
use Modules\Suivi\Policies\ModeleEditionPolicy;
use Modules\Suivi\Policies\ValidationDevisPolicy;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L4 § ADR-L4-08 — exercice de CHAQUE branche (octroi et refus) des
 * quatre Policies nouvelles, en complement de CumulRolesL4PolicyTest (preuve
 * de monotonie). ValidationDevisPolicy::viewAny est ICI verifiee IDENTIQUE
 * BRANCHE POUR BRANCHE a ::valider (API-L4, GET /suivi/validations-devis).
 */
class PolicyMethodesL4Test extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filiale;

    private Equipe $equipe;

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
        $this->equipe = Equipe::factory()->for($this->filiale, 'filiale')->create();

        $this->commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $this->equipe->getKey()]);
        $this->commercial->assignRole('commercial');

        $this->responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $this->equipe->getKey()]);
        $this->responsable->assignRole('responsable_commercial');
        // Le responsable DIRIGE l'equipe (core_equipe.responsable_id) : correctif
        // audit-UX F-05/F-06, sans quoi ValidationDevisPolicy::valider() ne
        // trouvait jamais l'equipe du responsable via son seul equipe_id.
        $this->equipe->update(['responsable_id' => $this->responsable->getKey()]);

        $this->dgFiliale = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->dgFiliale->assignRole('dg_filiale');

        $this->dirigeantGroupe = Utilisateur::factory()->compteGroupe()->create();
        $this->dirigeantGroupe->assignRole('dirigeant_groupe');

        $this->adminGroupe = Utilisateur::factory()->compteGroupe()->create();
        $this->adminGroupe->assignRole('admin_groupe');
    }

    public function test_articlepolicy_viewany_create_update(): void
    {
        $policy = new ArticlePolicy;

        // viewAny : granted largement, admin_groupe compris (page vide via le Global Scope, API-L4).
        foreach ([$this->commercial, $this->responsable, $this->dgFiliale, $this->dirigeantGroupe, $this->adminGroupe] as $utilisateur) {
            $this->assertTrue($policy->viewAny($utilisateur));
        }

        $this->assertFalse($policy->create($this->commercial), 'Un commercial ne fixe pas les bornes qui controlent ses propres remises.');
        $this->assertTrue($policy->create($this->responsable));
        $this->assertTrue($policy->create($this->dgFiliale));
        $this->assertFalse($policy->create($this->dirigeantGroupe));
        $this->assertFalse($policy->create($this->adminGroupe));

        $article = Article::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->assertFalse($policy->update($this->commercial, $article));
        $this->assertTrue($policy->update($this->responsable, $article));
        $this->assertTrue($policy->update($this->dgFiliale, $article));
        $this->assertFalse($policy->update($this->adminGroupe, $article));

        $autreFiliale = Filiale::factory()->for(Groupe::factory())->create();
        $articleAutreFiliale = Article::factory()->create(['filiale_id' => $autreFiliale->getKey()]);
        $this->assertFalse($policy->update($this->responsable, $articleAutreFiliale), 'Un responsable ne modifie pas le catalogue d\'une autre filiale.');
    }

    public function test_lignedevispolicy_viewany_update_sur_le_devis_parent(): void
    {
        $policy = new LigneDevisPolicy;

        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $this->commercial->getKey(),
        ]);
        $devis = Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $piste->getKey()]);

        $this->assertTrue($policy->viewAny($this->commercial, $devis));
        $this->assertTrue($policy->viewAny($this->responsable, $devis));
        $this->assertTrue($policy->viewAny($this->dgFiliale, $devis));
        $this->assertFalse($policy->viewAny($this->adminGroupe, $devis));

        $this->assertTrue($policy->update($this->commercial, $devis));
        $this->assertTrue($policy->update($this->responsable, $devis));
        $this->assertTrue($policy->update($this->dgFiliale, $devis));
        $this->assertFalse($policy->update($this->adminGroupe, $devis));

        $autrePorteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $autrePiste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $autrePorteur->getKey(),
        ]);
        $autreDevis = Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $autrePiste->getKey()]);
        $this->assertFalse($policy->update($this->commercial, $autreDevis), 'Un commercial hors piste ne compose pas le devis.');
    }

    public function test_validationdevispolicy_viewany_identique_branche_pour_branche_a_valider(): void
    {
        $policy = new ValidationDevisPolicy;

        $this->assertFalse($policy->viewAny($this->commercial));
        $this->assertTrue($policy->viewAny($this->responsable));
        $this->assertTrue($policy->viewAny($this->dgFiliale));
        $this->assertFalse($policy->viewAny($this->adminGroupe));

        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $this->equipe->getKey()]);
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $tiers->getKey(), 'porteur_id' => $auteur->getKey()]);
        $devis = Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $piste->getKey(), 'created_by' => $auteur->getKey()]);
        $validationNiveau1 = ValidationDevis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'devis_id' => $devis->getKey(), 'niveau' => 1]);
        $validationNiveau2 = ValidationDevis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'devis_id' => $devis->getKey(), 'niveau' => 2]);

        $this->assertFalse($policy->valider($this->commercial, $validationNiveau1));
        $this->assertTrue($policy->valider($this->responsable, $validationNiveau1), 'Le responsable decide le niveau 1 de l\'equipe de l\'auteur.');
        $this->assertFalse($policy->valider($this->responsable, $validationNiveau2), 'Le responsable ne decide jamais le niveau 2 (RG-31).');
        $this->assertTrue($policy->valider($this->dgFiliale, $validationNiveau1), 'Le DG decide les DEUX niveaux.');
        $this->assertTrue($policy->valider($this->dgFiliale, $validationNiveau2));
        $this->assertFalse($policy->valider($this->adminGroupe, $validationNiveau1));

        // L'auteur ne peut jamais valider son propre devis, meme s'il porte un role decideur.
        $auteur->assignRole('dg_filiale');
        $this->assertFalse($policy->valider($auteur, $validationNiveau1), 'RG-31 : le valideur ne peut pas etre l\'auteur.');
    }

    public function test_modeleeditionpolicy_viewany_create_update(): void
    {
        $policy = new ModeleEditionPolicy;

        foreach ([$this->commercial, $this->responsable, $this->dgFiliale, $this->dirigeantGroupe, $this->adminGroupe] as $utilisateur) {
            $this->assertTrue($policy->viewAny($utilisateur));
        }

        $this->assertFalse($policy->create($this->commercial));
        $this->assertTrue($policy->create($this->responsable));
        $this->assertTrue($policy->create($this->dgFiliale));
        $this->assertTrue($policy->create($this->adminGroupe), "L'admin groupe administre ce parametrage d'edition (nature Structure).");

        $modele = ModeleDevis::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->assertFalse($policy->update($this->commercial, $modele));
        $this->assertTrue($policy->update($this->responsable, $modele));
        $this->assertTrue($policy->update($this->dgFiliale, $modele));
        $this->assertTrue($policy->update($this->adminGroupe, $modele));
    }
}
