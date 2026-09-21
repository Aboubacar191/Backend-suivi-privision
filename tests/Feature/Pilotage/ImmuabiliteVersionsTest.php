<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\CritereScoring;
use Modules\Pilotage\Models\EtapeBareme;
use Modules\Pilotage\Models\GrilleScoring;
use Modules\Pilotage\Models\OptionCritere;
use Tests\TestCase;

/**
 * ADR-L5-03 — preuve, contre PostgreSQL reel, que l'en-tete et les lignes
 * filles d'une version de barème ou de grille deviennent IMMUABLES des
 * l'activation, a la seule exception de la transition 'actif' -> 'archive'
 * de l'en-tete.
 */
class ImmuabiliteVersionsTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Utilisateur $utilisateur;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->id]);
    }

    // -- pilotage.bareme_entree / pilotage.etape_bareme ---------------------

    public function test_une_version_de_bareme_en_brouillon_reste_librement_modifiable(): void
    {
        $bareme = $this->creerBareme('brouillon');

        DB::statement("UPDATE pilotage.bareme_entree SET date_effet = '2026-02-01' WHERE id = ?", [$bareme->id]);

        $bareme->refresh();
        $this->assertEquals('2026-02-01', $bareme->date_effet->toDateString());
    }

    public function test_le_trigger_refuse_la_modification_dun_bareme_actif(): void
    {
        $bareme = $this->creerBareme('actif');

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_version_figee');

        DB::statement('UPDATE pilotage.bareme_entree SET version = ? WHERE id = ?', [99, $bareme->id]);
    }

    public function test_le_trigger_accepte_la_transition_actif_vers_archive(): void
    {
        $bareme = $this->creerBareme('actif');

        DB::statement("UPDATE pilotage.bareme_entree SET statut = 'archive' WHERE id = ?", [$bareme->id]);

        $bareme->refresh();
        $this->assertSame('archive', $bareme->statut);
    }

    public function test_le_trigger_refuse_la_suppression_dun_bareme_actif(): void
    {
        $bareme = $this->creerBareme('actif');

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_version_figee');

        DB::statement('DELETE FROM pilotage.bareme_entree WHERE id = ?', [$bareme->id]);
    }

    public function test_le_trigger_refuse_la_modification_dune_etape_dun_bareme_actif(): void
    {
        $bareme = $this->creerBareme('actif');
        $etape = $this->creerEtape($bareme);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_version_figee');

        DB::statement('UPDATE pilotage.etape_bareme SET libelle = ? WHERE id = ?', ['Modifie', $etape->id]);
    }

    public function test_le_trigger_refuse_la_suppression_dune_etape_dun_bareme_archive(): void
    {
        $bareme = $this->creerBareme('actif');
        $etape = $this->creerEtape($bareme);

        DB::statement("UPDATE pilotage.bareme_entree SET statut = 'archive' WHERE id = ?", [$bareme->id]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_version_figee');

        DB::statement('DELETE FROM pilotage.etape_bareme WHERE id = ?', [$etape->id]);
    }

    public function test_une_etape_dun_bareme_en_brouillon_reste_librement_modifiable(): void
    {
        $bareme = $this->creerBareme('brouillon');
        $etape = $this->creerEtape($bareme);

        DB::statement('UPDATE pilotage.etape_bareme SET libelle = ? WHERE id = ?', ['Nouveau libelle', $etape->id]);

        $etape->refresh();
        $this->assertSame('Nouveau libelle', $etape->libelle);
    }

    // -- pilotage.grille_scoring / critere_scoring / option_critere --------

    public function test_le_trigger_refuse_la_modification_dune_grille_active(): void
    {
        $grille = $this->creerGrille('actif');

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_version_figee');

        DB::statement('UPDATE pilotage.grille_scoring SET version = ? WHERE id = ?', [99, $grille->id]);
    }

    public function test_le_trigger_refuse_la_modification_dun_critere_dune_grille_active(): void
    {
        $grille = $this->creerGrille('actif');
        $critere = $this->creerCritere($grille);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_version_figee');

        DB::statement('UPDATE pilotage.critere_scoring SET libelle = ? WHERE id = ?', ['Modifie', $critere->id]);
    }

    /**
     * Preuve specifique a l'option, jointure a DEUX niveaux
     * (option -> critere -> grille) portee par le trigger.
     */
    public function test_le_trigger_refuse_la_modification_dune_option_dune_grille_active(): void
    {
        $grille = $this->creerGrille('actif');
        $critere = $this->creerCritere($grille);
        $option = $this->creerOption($critere);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('pilotage_version_figee');

        DB::statement('UPDATE pilotage.option_critere SET points = ? WHERE id = ?', [50, $option->id]);
    }

    public function test_une_option_dune_grille_en_brouillon_reste_librement_modifiable(): void
    {
        $grille = $this->creerGrille('brouillon');
        $critere = $this->creerCritere($grille);
        $option = $this->creerOption($critere);

        DB::statement('UPDATE pilotage.option_critere SET points = ? WHERE id = ?', [77, $option->id]);

        $option->refresh();
        $this->assertSame(77, $option->points);
    }

    private function creerBareme(string $statut): BaremeEntree
    {
        return BaremeEntree::create([
            'filiale_id' => $this->filiale->id,
            'auteur_id' => $this->utilisateur->id,
            'version' => 1,
            'date_effet' => $statut === 'brouillon' ? null : '2026-01-01',
            'statut' => $statut,
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);
    }

    private function creerEtape(BaremeEntree $bareme): EtapeBareme
    {
        return EtapeBareme::create([
            'filiale_id' => $this->filiale->id,
            'bareme_id' => $bareme->id,
            'rang' => 1,
            'libelle' => 'Qualification',
            'proba_avec_concurrence' => '0.0500',
            'proba_sans_concurrence' => '0.0500',
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);
    }

    private function creerGrille(string $statut): GrilleScoring
    {
        return GrilleScoring::create([
            'filiale_id' => $this->filiale->id,
            'auteur_id' => $this->utilisateur->id,
            'version' => 1,
            'date_effet' => $statut === 'brouillon' ? null : '2026-01-01',
            'score_min' => 0,
            'statut' => $statut,
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);
    }

    private function creerCritere(GrilleScoring $grille): CritereScoring
    {
        return CritereScoring::create([
            'filiale_id' => $this->filiale->id,
            'grille_id' => $grille->id,
            'libelle' => 'Budget',
            'ordre' => 1,
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);
    }

    private function creerOption(CritereScoring $critere): OptionCritere
    {
        return OptionCritere::create([
            'filiale_id' => $this->filiale->id,
            'critere_id' => $critere->id,
            'libelle' => 'Confirme',
            'points' => 20,
            'ordre' => 1,
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);
    }
}
