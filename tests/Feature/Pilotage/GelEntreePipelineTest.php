<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\EtapeBareme;
use Modules\Pilotage\Models\LigneOffre;
use Tests\TestCase;

/**
 * ADR-L5-02, RG-P04, EF-P3.6 — preuve, contre PostgreSQL reel, que le
 * trigger trg_entree_pipeline_gel refuse EN BASE toute modification des
 * colonnes gelees de pilotage.entree_pipeline, et que le GEL EST PAR
 * COLONNE : ligne_offre_id et montant_estime restent modifiables, et
 * probabilite_base ne l'est que par un acte motive (EF-P3.6).
 */
class GelEntreePipelineTest extends TestCase
{
    use RefreshDatabase;

    private EntreePipeline $entree;

    private Utilisateur $utilisateur;

    private Piste $autrePiste;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $this->utilisateur = Utilisateur::factory()->create(['filiale_id' => $filiale->id]);
        $tiers = Tiers::factory()->create(['filiale_id' => $filiale->id]);
        $piste = Piste::factory()->create(['filiale_id' => $filiale->id, 'tiers_id' => $tiers->id]);
        $this->autrePiste = Piste::factory()->create(['filiale_id' => $filiale->id, 'tiers_id' => $tiers->id]);

        $ligneOffre = LigneOffre::create([
            'filiale_id' => $filiale->id,
            'libelle' => 'Etudes',
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);

        $bareme = BaremeEntree::create([
            'filiale_id' => $filiale->id,
            'auteur_id' => $this->utilisateur->id,
            'version' => 1,
            'date_effet' => '2026-01-01',
            'statut' => 'actif',
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);

        $etape = EtapeBareme::create([
            'filiale_id' => $filiale->id,
            'bareme_id' => $bareme->id,
            'rang' => 1,
            'libelle' => 'Qualification',
            'proba_avec_concurrence' => '0.0500',
            'proba_sans_concurrence' => '0.0500',
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);

        $this->entree = EntreePipeline::create([
            'filiale_id' => $filiale->id,
            'piste_id' => $piste->id,
            'ligne_offre_id' => $ligneOffre->id,
            'date_entree' => '2026-09-18',
            'bareme_id' => $bareme->id,
            'etape_bareme_id' => $etape->id,
            'concurrence_a_entree' => 'non',
            'probabilite_base' => '0.0500',
            'plafond' => '0.9000',
            'auteur_id' => $this->utilisateur->id,
            'montant_estime' => 1_000_000,
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);
    }

    public function test_le_trigger_refuse_la_modification_de_piste_id(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_entree_figee');

        DB::statement('UPDATE pilotage.entree_pipeline SET piste_id = ? WHERE id = ?', [$this->autrePiste->id, $this->entree->id]);
    }

    public function test_le_trigger_refuse_la_modification_du_plafond(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_entree_figee');

        DB::statement('UPDATE pilotage.entree_pipeline SET plafond = ? WHERE id = ?', ['0.5000', $this->entree->id]);
    }

    public function test_le_trigger_refuse_la_modification_de_date_entree(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_entree_figee');

        DB::statement('UPDATE pilotage.entree_pipeline SET date_entree = ? WHERE id = ?', ['2020-01-01', $this->entree->id]);
    }

    public function test_le_trigger_refuse_la_correction_de_probabilite_base_sans_motif(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('EF-P3.6');

        DB::statement('UPDATE pilotage.entree_pipeline SET probabilite_base = ? WHERE id = ?', ['0.1200', $this->entree->id]);
    }

    public function test_le_trigger_accepte_la_correction_de_probabilite_base_avec_corrige_par_et_motif(): void
    {
        DB::statement(
            'UPDATE pilotage.entree_pipeline SET probabilite_base = ?, corrige_par = ?, motif_correction = ? WHERE id = ?',
            ['0.1200', $this->utilisateur->id, 'Correction motivee (EF-P3.6)', $this->entree->id]
        );

        $this->entree->refresh();

        $this->assertSame('0.1200', $this->entree->probabilite_base);
        $this->assertSame($this->utilisateur->id, $this->entree->corrige_par);
    }

    public function test_le_trigger_accepte_la_modification_de_ligne_offre_id_et_montant_estime(): void
    {
        $nouvelleLigne = LigneOffre::create([
            'filiale_id' => $this->entree->filiale_id,
            'libelle' => 'Conseil',
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);

        DB::statement(
            'UPDATE pilotage.entree_pipeline SET ligne_offre_id = ?, montant_estime = ? WHERE id = ?',
            [$nouvelleLigne->id, 3_000_000, $this->entree->id]
        );

        $this->entree->refresh();

        $this->assertSame($nouvelleLigne->id, $this->entree->ligne_offre_id);
        $this->assertSame(3_000_000, $this->entree->montant_estime);
    }
}
