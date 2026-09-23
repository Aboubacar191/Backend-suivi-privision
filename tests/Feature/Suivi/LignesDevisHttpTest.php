<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\Article;
use Modules\Suivi\Models\LigneDevis;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Mission BACKEND-L4b — couche HTTP des lignes de devis et de leurs totaux :
 * GET/PUT /suivi/devis/{id}/lignes. API-L4, RG-30, RG-33, RG-34.
 *
 * Preuves exigees par la mission : cas nominal, refus de droit par role,
 * cloisonnement de filiale, 404 sur module inactif, 409 sur devis non
 * modifiable.
 */
class LignesDevisHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Groupe $groupe;

    private Filiale $filialeA;

    private Filiale $filialeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $this->groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($this->groupe)->create();
        $this->filialeB = Filiale::factory()->for($this->groupe)->create();

        $this->activerModuleSuivi($this->filialeA);
        $this->activerModuleSuivi($this->filialeB);
    }

    private function activerModuleSuivi(Filiale $filiale): void
    {
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);
    }

    private function jeton(Utilisateur $utilisateur): string
    {
        return $utilisateur->createToken('api')->plainTextToken;
    }

    private function requeteAvec(Utilisateur $utilisateur, ?int $filialeContexte = null): static
    {
        Auth::forgetGuards();

        $requete = $this->withHeader('Authorization', 'Bearer '.$this->jeton($utilisateur));

        if ($filialeContexte !== null) {
            $requete = $requete->withHeader('X-Filiale-Id', (string) $filialeContexte);
        }

        return $requete;
    }

    private function devisAvecPorteur(Filiale $filiale, Utilisateur $porteur, string $statut = 'brouillon'): Devis
    {
        $piste = Piste::factory()->create(['filiale_id' => $filiale->getKey(), 'porteur_id' => $porteur->getKey()]);

        return Devis::factory()->for($piste)->create([
            'filiale_id' => $filiale->getKey(),
            'statut' => $statut,
            'created_by' => $porteur->getKey(),
        ]);
    }

    // -----------------------------------------------------------------
    // GET /suivi/devis/{id}/lignes
    // -----------------------------------------------------------------

    public function test_get_lignes_module_suivi_inactif_rend_404_jamais_403(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        $commercial = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $commercial->assignRole('commercial');
        $devis = $this->devisAvecPorteur($filiale, $commercial);

        $reponse = $this->requeteAvec($commercial)->getJson('/api/v1/suivi/devis/'.$devis->getKey().'/lignes');

        $reponse->assertStatus(404);
    }

    public function test_get_lignes_cas_nominal_non_paginee(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $devis = $this->devisAvecPorteur($this->filialeA, $commercial);

        LigneDevis::factory()->count(2)->for($devis, 'devis')->create(['filiale_id' => $this->filialeA->getKey()]);

        $reponse = $this->requeteAvec($commercial)->getJson('/api/v1/suivi/devis/'.$devis->getKey().'/lignes');

        $reponse->assertOk();
        $reponse->assertJsonStructure([
            'data',
            'devis' => ['id', 'numero', 'version', 'statut', 'modifiable', 'totaux'],
            'totaux' => ['total_ht', 'total_tva', 'total_ttc', 'total_recurrent_mensuel_ht', 'remise_globale', 'ventilation_tva'],
        ]);
        $this->assertCount(2, $reponse->json('data'));
        $reponse->assertJsonMissingPath('meta');
    }

    public function test_get_lignes_devis_sans_ligne_rend_un_tableau_vide(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $devis = $this->devisAvecPorteur($this->filialeA, $commercial);

        $reponse = $this->requeteAvec($commercial)->getJson('/api/v1/suivi/devis/'.$devis->getKey().'/lignes');

        $reponse->assertOk();
        $this->assertCount(0, $reponse->json('data'));
    }

    public function test_get_lignes_refuse_pour_un_commercial_non_auteur(): void
    {
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $auteur->assignRole('commercial');
        $devis = $this->devisAvecPorteur($this->filialeA, $auteur);

        $autreCommercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $autreCommercial->assignRole('commercial');

        $reponse = $this->requeteAvec($autreCommercial)->getJson('/api/v1/suivi/devis/'.$devis->getKey().'/lignes');

        $reponse->assertStatus(403);
    }

    public function test_get_lignes_cloisonnement_par_filiale_rend_404(): void
    {
        $auteurA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $auteurA->assignRole('commercial');
        $devisA = $this->devisAvecPorteur($this->filialeA, $auteurA);

        $dgB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $dgB->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgB)->getJson('/api/v1/suivi/devis/'.$devisA->getKey().'/lignes');

        $reponse->assertStatus(404);
    }

    /**
     * ARCHI-L4 — un compte admin_groupe SEUL obtient 404 sur le devis :
     * perimetreCommercial() lui rend l'ensemble vide (nature Commerciale).
     */
    public function test_get_lignes_admin_groupe_seul_rend_404(): void
    {
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $auteur->assignRole('commercial');
        $devis = $this->devisAvecPorteur($this->filialeA, $auteur);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $reponse = $this->requeteAvec($admin, $this->filialeA->getKey())->getJson('/api/v1/suivi/devis/'.$devis->getKey().'/lignes');

        $reponse->assertStatus(404);
    }

    // -----------------------------------------------------------------
    // PUT /suivi/devis/{id}/lignes
    // -----------------------------------------------------------------

    public function test_put_lignes_module_suivi_inactif_rend_404_jamais_403(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        $commercial = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $commercial->assignRole('commercial');
        $devis = $this->devisAvecPorteur($filiale, $commercial);

        $reponse = $this->requeteAvec($commercial)->putJson('/api/v1/suivi/devis/'.$devis->getKey().'/lignes', ['lignes' => []]);

        $reponse->assertStatus(404);
    }

    public function test_put_lignes_cas_nominal_recalcule_les_totaux_avec_types_conformes(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $devis = $this->devisAvecPorteur($this->filialeA, $commercial);

        $reponse = $this->requeteAvec($commercial)->putJson('/api/v1/suivi/devis/'.$devis->getKey().'/lignes', [
            'lignes' => [
                ['designation' => 'Prestation', 'quantite' => '2.00', 'prix_unitaire_ht' => 1_500_000, 'taux_tva' => '18.00'],
            ],
        ]);

        $reponse->assertOk();
        $reponse->assertJsonCount(1, 'data');
        $reponse->assertJsonPath('data.0.total_ht', 3_000_000);
        $reponse->assertJsonPath('totaux.total_ht', 3_000_000);
        $reponse->assertJsonPath('totaux.total_tva', 540_000);
        $reponse->assertJsonPath('totaux.total_ttc', 3_540_000);

        $this->assertIsInt($reponse->json('data.0.total_ht'));
        $this->assertIsString($reponse->json('data.0.quantite'));
        $this->assertIsString($reponse->json('data.0.taux_tva'));

        $this->assertDatabaseHas('core.devis', ['id' => $devis->getKey(), 'total_ht' => 3_000_000]);
    }

    /**
     * RG-34 : un total envoye par le client (ici sur la ligne) est IGNORE
     * EN SILENCE — la FormRequest le declare 'prohibited', donc 422.
     */
    public function test_put_lignes_total_ht_envoye_par_le_client_est_rejete_en_422_sans_code(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $devis = $this->devisAvecPorteur($this->filialeA, $commercial);

        $reponse = $this->requeteAvec($commercial)->putJson('/api/v1/suivi/devis/'.$devis->getKey().'/lignes', [
            'lignes' => [
                ['designation' => 'Prestation', 'quantite' => '1.00', 'prix_unitaire_ht' => 100000, 'taux_tva' => '18.00', 'total_ht' => 999],
            ],
        ]);

        $reponse->assertStatus(422);
        $reponse->assertJsonMissingPath('code');
    }

    public function test_put_lignes_avec_article_copie_le_catalogue_quand_les_champs_sont_absents(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $devis = $this->devisAvecPorteur($this->filialeA, $commercial);
        $article = Article::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'designation' => 'Article catalogue',
            'prix_ht' => 250_000,
            'taux_tva' => '18.00',
        ]);

        $reponse = $this->requeteAvec($commercial)->putJson('/api/v1/suivi/devis/'.$devis->getKey().'/lignes', [
            'lignes' => [
                ['article_id' => $article->getKey(), 'quantite' => '1.00'],
            ],
        ]);

        $reponse->assertOk();
        $reponse->assertJsonPath('data.0.designation', 'Article catalogue');
        $reponse->assertJsonPath('data.0.prix_unitaire_ht', 250_000);
        $reponse->assertJsonPath('data.0.article.id', $article->getKey());
    }

    public function test_put_lignes_libre_sans_designation_rend_422_sans_code(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $devis = $this->devisAvecPorteur($this->filialeA, $commercial);

        $reponse = $this->requeteAvec($commercial)->putJson('/api/v1/suivi/devis/'.$devis->getKey().'/lignes', [
            'lignes' => [
                ['quantite' => '1.00', 'prix_unitaire_ht' => 10000, 'taux_tva' => '18.00'],
            ],
        ]);

        $reponse->assertStatus(422);
        $reponse->assertJsonMissingPath('code');
        $reponse->assertJsonValidationErrors(['lignes.0.designation']);
    }

    public function test_put_lignes_refuse_pour_un_commercial_non_auteur(): void
    {
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $auteur->assignRole('commercial');
        $devis = $this->devisAvecPorteur($this->filialeA, $auteur);

        $autreCommercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $autreCommercial->assignRole('commercial');

        $reponse = $this->requeteAvec($autreCommercial)->putJson('/api/v1/suivi/devis/'.$devis->getKey().'/lignes', ['lignes' => []]);

        $reponse->assertStatus(403);
    }

    /**
     * RG-06 — aucune branche 'dirigeant_groupe' sur une ecriture : il lit
     * un devis, il ne le compose pas.
     */
    public function test_put_lignes_refuse_pour_un_dirigeant_groupe(): void
    {
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $auteur->assignRole('commercial');
        $devis = $this->devisAvecPorteur($this->filialeA, $auteur);

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        $reponse = $this->requeteAvec($dirigeant, $this->filialeA->getKey())
            ->putJson('/api/v1/suivi/devis/'.$devis->getKey().'/lignes', ['lignes' => []]);

        $reponse->assertStatus(403);
    }

    public function test_put_lignes_cloisonnement_par_filiale_rend_404(): void
    {
        $auteurA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $auteurA->assignRole('commercial');
        $devisA = $this->devisAvecPorteur($this->filialeA, $auteurA);

        $responsableB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $responsableB->assignRole('responsable_commercial');

        $reponse = $this->requeteAvec($responsableB)->putJson('/api/v1/suivi/devis/'.$devisA->getKey().'/lignes', ['lignes' => []]);

        $reponse->assertStatus(404);
    }

    /**
     * RG-33 — 409 rendu par la GARDE DE SERVICE (statut fige). La preuve
     * par le TRIGGER PostgreSQL, en SQL direct, vit dans
     * tests/Feature/Suivi/Services/LigneDevisTest.php (chemin que la garde
     * applicative ne couvre pas).
     */
    public function test_put_lignes_devis_valide_rend_409_devis_non_modifiable(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $devis = $this->devisAvecPorteur($this->filialeA, $commercial, statut: 'valide');

        $reponse = $this->requeteAvec($commercial)->putJson('/api/v1/suivi/devis/'.$devis->getKey().'/lignes', [
            'lignes' => [['designation' => 'X', 'quantite' => '1.00', 'prix_unitaire_ht' => 1000, 'taux_tva' => '18.00']],
        ]);

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'devis_non_modifiable');
    }

    public function test_put_lignes_gel_du_catalogue_modifier_larticle_apres_coup_ne_change_pas_la_ligne(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $devis = $this->devisAvecPorteur($this->filialeA, $commercial);
        $article = Article::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'designation' => 'Avant modification',
            'prix_ht' => 100_000,
            'taux_tva' => '18.00',
        ]);

        $this->requeteAvec($commercial)->putJson('/api/v1/suivi/devis/'.$devis->getKey().'/lignes', [
            'lignes' => [['article_id' => $article->getKey(), 'quantite' => '1.00']],
        ])->assertOk();

        // Modification du catalogue APRES la creation de la ligne.
        $article->update(['designation' => 'Apres modification', 'prix_ht' => 1]);

        $reponse = $this->requeteAvec($commercial)->getJson('/api/v1/suivi/devis/'.$devis->getKey().'/lignes');

        $reponse->assertOk();
        $reponse->assertJsonPath('data.0.designation', 'Avant modification');
        $reponse->assertJsonPath('data.0.prix_unitaire_ht', 100_000);
    }
}
