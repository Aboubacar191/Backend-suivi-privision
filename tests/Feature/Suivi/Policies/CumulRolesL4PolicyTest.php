<?php

namespace Tests\Feature\Suivi\Policies;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\PerimetreSupervision;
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
 * ARCHI-L4 § ADR-L4-08 — BUG-L1-14, deja paye deux fois : « chaque branche
 * est un octroi CONDITIONNEL, jamais un refus au nom d'un autre role
 * porte ». UN TEST DE CUMUL PAR POLICY DE L4, chacun construit sur le MEME
 * principe : un role qui, SEUL, refuserait l'acces est combine a un role
 * qui, seul, l'accorderait — la combinaison doit accorder, jamais refuser.
 * Un `if (commercial) return false;` place avant le match ferait echouer
 * chacun de ces quatre tests.
 */
class CumulRolesL4PolicyTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filialeA;

    private Filiale $filialeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($groupe)->create();
        $this->filialeB = Filiale::factory()->for($groupe)->create();
    }

    /**
     * ArticlePolicy::update — 'commercial' => false, 'responsable_commercial'
     * => true sur sa filiale. Le cumul des deux doit accorder : 'commercial'
     * ne retire rien a 'responsable_commercial'.
     */
    public function test_articlepolicy_cumul_commercial_et_responsable_commercial_accorde_lecriture(): void
    {
        $cumule = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $cumule->assignRole(['commercial', 'responsable_commercial']);

        $article = Article::factory()->create(['filiale_id' => $this->filialeA->getKey()]);

        $this->assertTrue(
            (new ArticlePolicy)->update($cumule, $article),
            "Le cumul commercial + responsable_commercial doit accorder l'ecriture sur le catalogue de sa filiale."
        );
    }

    /**
     * LigneDevisPolicy::viewAny — meme scenario que BUG-L1-14 : dg_filiale
     * sur A, dirigeant_groupe supervisant SEULEMENT B. Le devis est en B :
     * dg_filiale(A) seul refuserait, dirigeant_groupe(supervise B) seul
     * accorderait. Le cumul doit accorder.
     */
    public function test_lignedevispolicy_cumul_dg_filiale_et_dirigeant_groupe_voit_le_devis_de_la_filiale_supervisee(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();

        $cumule = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $cumule->assignRole(['dg_filiale', 'dirigeant_groupe']);

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $cumule->getKey(),
            'filiale_id' => $this->filialeB->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $porteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $porteur->getKey(),
        ]);
        $devisEnB = Devis::factory()->create(['filiale_id' => $this->filialeB->getKey(), 'piste_id' => $piste->getKey()]);

        $this->assertTrue(
            (new LigneDevisPolicy)->viewAny($cumule, $devisEnB),
            'dg_filiale(A) + dirigeant_groupe(supervise B) doit voir les lignes du devis de B.'
        );
    }

    /**
     * ValidationDevisPolicy::valider — 'commercial' => false, 'dg_filiale'
     * => true sur sa filiale (hors auteur). Le cumul doit accorder.
     */
    public function test_validationdevispolicy_cumul_commercial_et_dg_filiale_accorde_la_validation(): void
    {
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $cumule = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $cumule->assignRole(['commercial', 'dg_filiale']);

        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $auteur->getKey(),
        ]);
        $devis = Devis::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'piste_id' => $piste->getKey(),
            'created_by' => $auteur->getKey(),
        ]);
        $validation = ValidationDevis::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'devis_id' => $devis->getKey(),
            'niveau' => 2,
        ]);

        $this->assertTrue(
            (new ValidationDevisPolicy)->valider($cumule, $validation),
            'Le cumul commercial + dg_filiale doit accorder la validation (le valideur n\'est pas l\'auteur).'
        );
    }

    /**
     * ModeleEditionPolicy::update — 'commercial' => false, 'admin_groupe'
     * => true (Structure). Le cumul doit accorder.
     */
    public function test_modeleeditionpolicy_cumul_commercial_et_admin_groupe_accorde_lecriture(): void
    {
        $cumule = Utilisateur::factory()->compteGroupe()->create();
        $cumule->assignRole(['commercial', 'admin_groupe']);

        $modele = ModeleDevis::factory()->create(['filiale_id' => $this->filialeA->getKey()]);

        $this->assertTrue(
            (new ModeleEditionPolicy)->update($cumule, $modele),
            "Le cumul commercial + admin_groupe doit accorder l'ecriture du modele d'edition."
        );
    }
}
