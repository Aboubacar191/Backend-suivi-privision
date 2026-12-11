<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\AffectationPiste;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\MotifPerte;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L2 tag Pistes — GET/POST /pistes, GET/PATCH /pistes/{id},
 * POST /pistes/{id}/statut, POST /pistes/{id}/porteur. RG-02, RG-13, RG-16,
 * RG-22, CA-33, CA-40.
 */
class PistesHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filiale;

    private Utilisateur $commercial;

    private Tiers $tiers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->commercial->assignRole('commercial');
        $this->tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    private function jeton(Utilisateur $utilisateur): string
    {
        return $utilisateur->createToken('api')->plainTextToken;
    }

    public function test_creation_dune_piste_pose_le_porteur_et_laffectation_source(): void
    {
        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/pistes', [
                'tiers_id' => $this->tiers->getKey(),
                'intitule' => 'Refonte du systeme commercial',
                'porteur_id' => $this->commercial->getKey(),
            ]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('statut', 'qualification');
        $reponse->assertJsonPath('archive', false);
        $reponse->assertJsonPath('porteur.id', $this->commercial->getKey());
        $reponse->assertJsonPath('concurrence', 'inconnu');

        $this->assertDatabaseHas('core_affectation_piste', [
            'piste_id' => $reponse->json('id'),
            'utilisateur_id' => $this->commercial->getKey(),
            'role' => 'porteur',
        ]);
    }

    /**
     * CA-33 — un co-commercial d'une AUTRE filiale est refuse (422, pas
     * 403 : un 403 revelerait son existence).
     */
    public function test_ca33_un_co_commercial_dune_autre_filiale_est_refuse(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        $utilisateurHorsFiliale = Utilisateur::factory()->create(['filiale_id' => $filialeB->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/pistes', [
                'tiers_id' => $this->tiers->getKey(),
                'intitule' => 'Extension du parc informatique',
                'porteur_id' => $this->commercial->getKey(),
                'co_commerciaux_ids' => [$utilisateurHorsFiliale->getKey()],
            ]);

        $reponse->assertStatus(422);
        $this->assertSame(0, Piste::query()->count(), 'Aucune creation partielle.');
    }

    /**
     * CA-33 — deux porteurs actifs sur une meme piste : la base le refuse
     * (index unique partiel), preuve au niveau service deja livree
     * (AffectationPisteTest) ; ici, on prouve que le porteur ne peut pas
     * etre change vers un utilisateur d'une autre filiale par HTTP.
     */
    public function test_ca33_changer_le_porteur_vers_un_utilisateur_dune_autre_filiale_est_refuse(): void
    {
        // L'affectation porteur active de $this->commercial est posee par
        // PisteFactory (BUG-L4-01), comme definirPorteur() le fait en
        // production : la recreer ici serait un doublon strict
        // (uq_affectation_piste_active).
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey(), 'porteur_id' => $this->commercial->getKey()]);

        $groupe = Groupe::factory()->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        $utilisateurHorsFiliale = Utilisateur::factory()->create(['filiale_id' => $filialeB->getKey()]);

        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $responsable->assignRole('dg_filiale');

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($responsable))
            ->postJson('/api/v1/pistes/'.$piste->getKey().'/porteur', ['porteur_id' => $utilisateurHorsFiliale->getKey()]);

        $reponse->assertStatus(422);
        $this->assertSame($this->commercial->getKey(), $piste->fresh()->porteur_id);
    }

    /**
     * RG-16 — motif requis pour perdue/abandonnee : 422 code motif_requis.
     */
    public function test_motif_requis_pour_marquer_une_piste_perdue(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey(), 'porteur_id' => $this->commercial->getKey(), 'statut' => 'en_cours']);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/pistes/'.$piste->getKey().'/statut', ['statut' => 'perdue']);

        $reponse->assertStatus(422);
        $reponse->assertJsonPath('code', 'motif_requis');

        $motif = MotifPerte::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $avecMotif = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/pistes/'.$piste->getKey().'/statut', ['statut' => 'perdue', 'motif_id' => $motif->getKey()]);

        $avecMotif->assertOk();
        $avecMotif->assertJsonPath('statut', 'perdue');
    }

    /**
     * RG-16 — gagnee exige un devis ACCEPTE : sans lui, 409.
     */
    public function test_gagnee_sans_devis_accepte_est_refusee(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey(), 'porteur_id' => $this->commercial->getKey(), 'statut' => 'negociation']);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/pistes/'.$piste->getKey().'/statut', ['statut' => 'gagnee']);

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'transition_statut_interdite');
    }

    /**
     * RG-16 — avec un devis ACCEPTE sur la piste, gagnee reussit.
     */
    public function test_gagnee_avec_devis_accepte_reussit(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey(), 'porteur_id' => $this->commercial->getKey(), 'statut' => 'negociation']);
        Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $piste->getKey(), 'statut' => 'accepte']);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/pistes/'.$piste->getKey().'/statut', ['statut' => 'gagnee']);

        $reponse->assertOk();
        $reponse->assertJsonPath('statut', 'gagnee');
        $this->assertNotNull($reponse->json('gagnee_le'));
    }

    /**
     * Audit du 2026-12-02 (pipeline commercial, KPI « Gagné ce mois ») —
     * gagnee_le reste la date de la TRANSITION, meme si la piste est
     * modifiee plus tard (updated_at avance, gagnee_le non).
     */
    public function test_gagnee_le_ne_bouge_pas_quand_la_piste_est_modifiee_plus_tard(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey(), 'porteur_id' => $this->commercial->getKey(), 'statut' => 'negociation']);
        Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $piste->getKey(), 'statut' => 'accepte']);

        $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/pistes/'.$piste->getKey().'/statut', ['statut' => 'gagnee'])
            ->assertOk();

        $gagneeLeInitial = $piste->fresh()->derniereTransitionGagnee->date->toJSON();

        $this->travel(10)->days();
        $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/pistes/'.$piste->getKey(), ['intitule' => 'Intitule mis a jour plus tard']);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/pistes/'.$piste->getKey());

        $reponse->assertOk();
        $reponse->assertJsonPath('gagnee_le', $gagneeLeInitial);
        $this->assertNotSame($gagneeLeInitial, $reponse->json('updated_at'), 'updated_at a bien avance, gagnee_le non : la preuve du correctif.');
    }

    public function test_offre_emise_nest_pas_atteignable_directement(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey(), 'porteur_id' => $this->commercial->getKey(), 'statut' => 'en_cours']);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/pistes/'.$piste->getKey().'/statut', ['statut' => 'offre_emise']);

        $reponse->assertStatus(422);
        $this->assertSame('en_cours', $piste->fresh()->statut);
    }

    public function test_statut_et_porteur_id_sont_refuses_sur_patch(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey(), 'porteur_id' => $this->commercial->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/pistes/'.$piste->getKey(), ['statut' => 'en_cours']);

        $reponse->assertStatus(422);

        $reponsePorteur = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/pistes/'.$piste->getKey(), ['porteur_id' => $this->commercial->getKey()]);

        $reponsePorteur->assertStatus(422);
    }

    /**
     * CA-40, RG-22 — archive=true est la SEULE sortie d'une piste, aucun
     * DELETE n'existe.
     */
    public function test_ca40_archive_est_la_seule_sortie_aucun_delete(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey(), 'porteur_id' => $this->commercial->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->deleteJson('/api/v1/pistes/'.$piste->getKey());
        $this->assertContains($reponse->status(), [404, 405]);

        $archivage = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/pistes/'.$piste->getKey(), ['archive' => true]);

        $archivage->assertOk();
        $archivage->assertJsonPath('archive', true);
        $this->assertNotNull(Piste::query()->find($piste->getKey()), 'Aucune suppression physique.');
    }

    /**
     * CA-40, cas limite SPEC-L2 — un devis emis sur une piste archivee
     * reste coherent : archiver ne touche ni les devis ni les activites.
     */
    public function test_archiver_une_piste_ne_supprime_pas_ses_devis(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey(), 'porteur_id' => $this->commercial->getKey()]);
        $devis = Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $piste->getKey()]);

        $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/pistes/'.$piste->getKey(), ['archive' => true])
            ->assertOk();

        $this->assertNotNull(Devis::query()->find($devis->getKey()));
    }

    public function test_pagination_par_page_est_plafonnee_a_cent(): void
    {
        Piste::factory()->count(110)->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey(), 'porteur_id' => $this->commercial->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/pistes?par_page=500');

        $reponse->assertOk();
        $reponse->assertJsonPath('meta.par_page', 100);
        $this->assertCount(100, $reponse->json('data'));
    }

    /**
     * EF-7.8 — PATCH categories_solution_ids REMPLACE l'ensemble ; un
     * tableau vide les retire toutes.
     */
    public function test_patch_categories_solution_ids_remplace_lensemble(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey(), 'porteur_id' => $this->commercial->getKey()]);
        $categorieA = CategorieSolution::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $categorieB = CategorieSolution::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $premier = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/pistes/'.$piste->getKey(), ['categories_solution_ids' => [$categorieA->getKey(), $categorieB->getKey()]]);
        $premier->assertOk();

        $this->assertDatabaseCount('core_piste_categorie_solution', 2);

        $second = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/pistes/'.$piste->getKey(), ['categories_solution_ids' => []]);
        $second->assertOk();

        $this->assertDatabaseCount('core_piste_categorie_solution', 0);
    }

    /**
     * RG-02, CA-33 — PATCH co_commerciaux_ids REMPLACE l'ensemble des
     * co-commerciaux ACTIFS, sans jamais supprimer de ligne (RG-22) : une
     * cloture (date_fin) pour les retires, une nouvelle ligne pour les
     * ajoutes.
     */
    public function test_patch_co_commerciaux_ids_remplace_lensemble_actif(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey(), 'porteur_id' => $this->commercial->getKey()]);
        $coA = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $coB = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $premier = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/pistes/'.$piste->getKey(), ['co_commerciaux_ids' => [$coA->getKey()]]);
        $premier->assertOk();

        $this->assertDatabaseHas('core_affectation_piste', ['piste_id' => $piste->getKey(), 'utilisateur_id' => $coA->getKey(), 'role' => 'co_commercial', 'date_fin' => null]);

        $second = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/pistes/'.$piste->getKey(), ['co_commerciaux_ids' => [$coB->getKey()]]);
        $second->assertOk();

        $ligneA = AffectationPiste::query()->where('piste_id', $piste->getKey())->where('utilisateur_id', $coA->getKey())->first();
        $this->assertNotNull($ligneA, 'RG-22 : aucune suppression physique.');
        $this->assertNotNull($ligneA->date_fin, 'Co-commercial retire : affectation cloturee.');

        $this->assertDatabaseHas('core_affectation_piste', ['piste_id' => $piste->getKey(), 'utilisateur_id' => $coB->getKey(), 'role' => 'co_commercial', 'date_fin' => null]);
    }

    /**
     * RG-02 — le porteur ne peut jamais figurer dans co_commerciaux_ids.
     */
    public function test_le_porteur_ne_peut_pas_figurer_dans_co_commerciaux_ids(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey(), 'porteur_id' => $this->commercial->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/pistes/'.$piste->getKey(), ['co_commerciaux_ids' => [$this->commercial->getKey()]]);

        $reponse->assertStatus(422);
    }
}
