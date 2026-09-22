<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\EtapeBareme;
use Modules\Pilotage\Models\Evaluation;
use Modules\Pilotage\Models\GrilleScoring;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Services\CalculProbabilite;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * RG-P08, RG-P09 — docs/tests.md § 1, ADR-L5-01,
 * seuils_qualite.valeurs_de_reference_RG_P08_reproduites (SEUIL EXACT : SIX,
 * PAS CINQ). Les six valeurs de reference sont un CONTRAT : elles ne sont
 * JAMAIS ajustees pour faire passer du code — si le code diverge, c'est le
 * code qui a tort.
 */
class CalculProbabiliteTest extends TestCase
{
    use RefreshDatabase;

    private CalculProbabilite $service;

    private Filiale $filiale;

    private Tiers $tiers;

    private Utilisateur $utilisateur;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new CalculProbabilite;

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->id]);
        $this->tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->id]);
    }

    /**
     * docs/tests.md § 1 — base, plafond, score, score_min, attendu.
     *
     * @return array<string, array{0: string, 1: string, 2: int, 3: int, 4: string}>
     */
    public static function valeursDeReferenceRgP08(): array
    {
        return [
            '0,05/0,90 score=score_min=31 -> 0,0500' => ['0.0500', '0.9000', 31, 31, '0.0500'],
            '0,05/0,90 score=50 -> 0,2841' => ['0.0500', '0.9000', 31, 50, '0.2841'],
            '0,05/0,90 score=74 -> 0,5797' => ['0.0500', '0.9000', 31, 74, '0.5797'],
            '0,05/0,90 score=100 -> 0,9000' => ['0.0500', '0.9000', 31, 100, '0.9000'],
            '0,15/0,95 score=65 -> 0,5442' => ['0.1500', '0.9500', 31, 65, '0.5442'],
            '0,15/0,90 score=65 -> 0,5196' => ['0.1500', '0.9000', 31, 65, '0.5196'],
        ];
    }

    #[DataProvider('valeursDeReferenceRgP08')]
    public function test_reproduit_les_six_valeurs_de_reference_rg_p08(string $base, string $plafond, int $scoreMin, int $score, string $attendu): void
    {
        $piste = $this->creerPiste('en_cours');
        $entree = $this->creerEntree($piste, $base, $plafond);
        $this->creerEvaluation($piste, $entree, $scoreMin, $score);

        $this->assertSame($attendu, $this->service->pourPiste($piste->id), "Comparaison en CHAINE, sans tolerance, pour ({$base}, {$plafond}, score_min={$scoreMin}, score={$score}).");
    }

    public function test_piste_gagnee_rend_un(): void
    {
        $piste = $this->creerPiste('gagnee');
        $entree = $this->creerEntree($piste, '0.0500', '0.9000');
        $this->creerEvaluation($piste, $entree, 31, 74);

        $this->assertSame('1.0000', $this->service->pourPiste($piste->id));
    }

    public function test_piste_perdue_rend_zero(): void
    {
        $piste = $this->creerPiste('perdue');
        $entree = $this->creerEntree($piste, '0.0500', '0.9000');

        $this->assertSame('0.0000', $this->service->pourPiste($piste->id));
    }

    public function test_piste_abandonnee_rend_zero(): void
    {
        $piste = $this->creerPiste('abandonnee');
        $entree = $this->creerEntree($piste, '0.0500', '0.9000');

        $this->assertSame('0.0000', $this->service->pourPiste($piste->id));
    }

    public function test_sans_evaluation_rend_la_base(): void
    {
        $piste = $this->creerPiste('en_cours');
        $this->creerEntree($piste, '0.0500', '0.9000');

        $this->assertSame('0.0500', $this->service->pourPiste($piste->id));
    }

    public function test_sans_entree_au_pipeline_rend_null(): void
    {
        $piste = $this->creerPiste('en_cours');

        $this->assertNull($this->service->pourPiste($piste->id));
    }

    public function test_un_identifiant_de_piste_inexistant_rend_null(): void
    {
        $this->assertNull($this->service->pourPiste(999_999_999));
        $this->assertSame([999_999_999 => null], $this->service->pourPistes([999_999_999]));
    }

    /**
     * chk_grille_scoring_score_min (ADR-L5-04) refuse EN BASE une grille
     * ACTIVE degeneree (score_min = 100) : impossible de reproduire ce cas
     * via une grille 'actif'. Le brouillon n'est pas soumis a cette
     * contrainte — c'est le SEUL etat qui permet de prouver le troisieme
     * filet independant de CalculProbabilite (docs/calculs.md lignes 34-35).
     */
    public function test_score_min_a_cent_rend_le_plafond_sans_division_par_zero(): void
    {
        $piste = $this->creerPiste('en_cours');
        $entree = $this->creerEntree($piste, '0.0500', '0.9000');
        $this->creerEvaluation($piste, $entree, 100, 100, statutGrille: 'brouillon');

        $this->assertSame('0.9000', $this->service->pourPiste($piste->id));
    }

    /**
     * chk_evaluation_score CHECK (score BETWEEN 0 AND 100) refuse EN BASE
     * tout score hors bornes, sans exception de statut : aucune ecriture
     * Eloquent normale ne peut donc produire ce cas. Le garde de
     * CalculProbabilite::ajuster() protege contre une entree qui
     * contournerait ce filet (import, restauration, contrainte retiree) ;
     * on le prouve en appelant la methode PRIVEE directement sur des
     * instances NON PERSISTEES, par Reflection — meme technique que
     * tests/Feature/Core/Services/TransitionStatutPisteTest.php.
     */
    public function test_score_hors_bornes_leve_une_exception_metier(): void
    {
        $this->expectException(DonneeInvalideMetier::class);

        $this->invoquerAjuster(scoreMin: 31, score: 101);
    }

    public function test_score_negatif_leve_une_exception_metier(): void
    {
        $this->expectException(DonneeInvalideMetier::class);

        $this->invoquerAjuster(scoreMin: 31, score: -1);
    }

    private function invoquerAjuster(int $scoreMin, int $score): mixed
    {
        $entree = (new EntreePipeline)->forceFill([
            'probabilite_base' => '0.0500',
            'plafond' => '0.9000',
        ]);

        $grille = (new GrilleScoring)->forceFill(['score_min' => $scoreMin]);

        $evaluation = (new Evaluation)->forceFill(['score' => $score]);
        $evaluation->setRelation('grille', $grille);

        $methode = new \ReflectionMethod(CalculProbabilite::class, 'ajuster');
        $methode->setAccessible(true);

        return $methode->invoke($this->service, $entree, $evaluation);
    }

    public function test_score_sous_le_score_min_rend_la_base_bornage_bas(): void
    {
        $piste = $this->creerPiste('en_cours');
        $entree = $this->creerEntree($piste, '0.0500', '0.9000');
        $this->creerEvaluation($piste, $entree, 31, 10);

        $this->assertSame('0.0500', $this->service->pourPiste($piste->id));
    }

    public function test_la_forme_groupee_pourpistes_rend_le_meme_resultat_que_pourpiste(): void
    {
        $pisteGagnee = $this->creerPiste('gagnee');
        $piste74 = $this->creerPiste('en_cours');
        $entree74 = $this->creerEntree($piste74, '0.0500', '0.9000');
        $this->creerEvaluation($piste74, $entree74, 31, 74);
        $pisteSansEntree = $this->creerPiste('en_cours');

        $resultat = $this->service->pourPistes([$pisteGagnee->id, $piste74->id, $pisteSansEntree->id]);

        $this->assertSame([
            $pisteGagnee->id => '1.0000',
            $piste74->id => '0.5797',
            $pisteSansEntree->id => null,
        ], $resultat);
    }

    public function test_la_forme_groupee_rend_un_tableau_vide_sur_une_liste_vide(): void
    {
        $this->assertSame([], $this->service->pourPistes([]));
    }

    /**
     * ADR-L5-01 — les deux conversions n'existent qu'ici, et n'appellent
     * jamais floatval().
     */
    public function test_endixmilliemes_et_endecimal_sont_symetriques(): void
    {
        $this->assertSame(5797, CalculProbabilite::enDixMilliemes('0.5797'));
        $this->assertSame('0.5797', CalculProbabilite::enDecimal(5797));
        $this->assertSame(0, CalculProbabilite::enDixMilliemes('0.0000'));
        $this->assertSame('0.0000', CalculProbabilite::enDecimal(0));
    }

    public function test_endixmilliemes_refuse_un_format_invalide(): void
    {
        $this->expectException(DonneeInvalideMetier::class);

        CalculProbabilite::enDixMilliemes('0.579');
    }

    private function creerPiste(string $statut): Piste
    {
        return Piste::factory()->create([
            'filiale_id' => $this->filiale->id,
            'tiers_id' => $this->tiers->id,
            'statut' => $statut,
        ]);
    }

    private function creerEntree(Piste $piste, string $base, string $plafond): EntreePipeline
    {
        $ligneOffre = LigneOffre::create([
            'filiale_id' => $this->filiale->id,
            'libelle' => 'Etudes '.$piste->id,
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);

        $bareme = BaremeEntree::create([
            'filiale_id' => $this->filiale->id,
            'auteur_id' => $this->utilisateur->id,
            'version' => 1,
            'date_effet' => '2026-01-01',
            'statut' => 'actif',
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);

        $etape = EtapeBareme::create([
            'filiale_id' => $this->filiale->id,
            'bareme_id' => $bareme->id,
            'rang' => 1,
            'libelle' => 'Qualification',
            'proba_avec_concurrence' => $base,
            'proba_sans_concurrence' => $base,
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);

        return EntreePipeline::create([
            'filiale_id' => $this->filiale->id,
            'piste_id' => $piste->id,
            'ligne_offre_id' => $ligneOffre->id,
            'date_entree' => '2026-01-15',
            'bareme_id' => $bareme->id,
            'etape_bareme_id' => $etape->id,
            'concurrence_a_entree' => 'non',
            'probabilite_base' => $base,
            'plafond' => $plafond,
            'auteur_id' => $this->utilisateur->id,
            'montant_estime' => 1_000_000,
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);
    }

    private function creerEvaluation(Piste $piste, EntreePipeline $entree, int $scoreMin, int $score, string $statutGrille = 'actif'): Evaluation
    {
        $grille = GrilleScoring::create([
            'filiale_id' => $this->filiale->id,
            'auteur_id' => $this->utilisateur->id,
            'version' => 1,
            'date_effet' => '2026-01-01',
            'score_min' => $scoreMin,
            'statut' => $statutGrille,
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);

        return Evaluation::create([
            'filiale_id' => $this->filiale->id,
            'piste_id' => $piste->id,
            'grille_id' => $grille->id,
            'auteur_id' => $this->utilisateur->id,
            'date' => '2026-02-01',
            'score' => $score,
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);
    }
}
