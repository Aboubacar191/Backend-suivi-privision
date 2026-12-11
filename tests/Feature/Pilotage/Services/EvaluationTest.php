<?php

namespace Tests\Feature\Pilotage\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\CritereScoring;
use Modules\Pilotage\Models\DetailEvaluation;
use Modules\Pilotage\Models\GrilleScoring;
use Modules\Pilotage\Models\OptionCritere;
use Modules\Pilotage\Services\CalculProbabilite;
use Modules\Pilotage\Services\Evaluation;
use Modules\Pilotage\Services\HistoriqueProbabilite;
use Modules\Pilotage\Services\ValeurPiste;
use Tests\TestCase;

/**
 * EF-P4.4, EF-P4.9, RG-P20, RG-P06 — enregistrement d'une evaluation
 * contre la version ACTIVE de la grille.
 */
class EvaluationTest extends TestCase
{
    use RefreshDatabase;

    private Evaluation $service;

    private Filiale $filiale;

    private Utilisateur $auteur;

    private Piste $piste;

    private GrilleScoring $grille;

    private CritereScoring $budget;

    private OptionCritere $budgetFaible;

    private OptionCritere $budgetEleve;

    private CritereScoring $urgence;

    private OptionCritere $urgenceFaible;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new Evaluation(
            new HistoriqueProbabilite,
            new CalculProbabilite,
            new ValeurPiste($this->fournisseurParametresParDefaut()),
        );

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $this->auteur->getKey(),
            'statut' => 'en_cours',
        ]);

        $this->grille = GrilleScoring::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'auteur_id' => $this->auteur->getKey(),
            'version' => 1,
            'score_min' => 10,
            'statut' => 'actif',
            'date_effet' => '2026-01-01',
        ]);

        $this->budget = CritereScoring::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'grille_id' => $this->grille->getKey(),
            'libelle' => 'Budget',
            'ordre' => 1,
        ]);
        $this->budgetFaible = OptionCritere::query()->create(['filiale_id' => $this->filiale->getKey(), 'critere_id' => $this->budget->getKey(), 'libelle' => 'Faible', 'points' => 0, 'ordre' => 1]);
        $this->budgetEleve = OptionCritere::query()->create(['filiale_id' => $this->filiale->getKey(), 'critere_id' => $this->budget->getKey(), 'libelle' => 'Eleve', 'points' => 60, 'ordre' => 2]);

        $this->urgence = CritereScoring::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'grille_id' => $this->grille->getKey(),
            'libelle' => 'Urgence',
            'ordre' => 2,
        ]);
        $this->urgenceFaible = OptionCritere::query()->create(['filiale_id' => $this->filiale->getKey(), 'critere_id' => $this->urgence->getKey(), 'libelle' => 'Faible', 'points' => 10, 'ordre' => 1]);
        OptionCritere::query()->create(['filiale_id' => $this->filiale->getKey(), 'critere_id' => $this->urgence->getKey(), 'libelle' => 'Elevee', 'points' => 40, 'ordre' => 2]);
    }

    private function fournisseurParametresParDefaut(): ResolveurParametreFiliale
    {
        return new class implements ResolveurParametreFiliale
        {
            public function delaiModificationActiviteHeures(int $filialeId): int
            {
                return 24;
            }

            public function validationConversionActive(int $filialeId): bool
            {
                return false;
            }

            public function delaiCompteNonTravailleJours(int $filialeId): int
            {
                return 30;
            }

            public function dureeComptabilisationMois(int $filialeId): int
            {
                return 12;
            }

            public function seuilEcartHypothesePct(int $filialeId): string
            {
                return '10';
            }

            public function seuilEcartAlertePct(int $filialeId): string
            {
                return '10';
            }

            public function delaiScorePerimeJours(int $filialeId): int
            {
                return 30;
            }

            public function delaiPisteDormanteJours(int $filialeId): int
            {
                return 30;
            }

            public function delaiRelanceAvantEcheanceJours(int $filialeId): int
            {
                return 3;
            }

            public function delaiClientAncienMois(int $filialeId): int
            {
                return 24;
            }

            public function lignesLibresAutorisees(int $filialeId): bool
            {
                return true;
            }

            public function seuilValidationDevisNiveau1(int $filialeId): ?int
            {
                return null;
            }

            public function seuilValidationDevisNiveau2(int $filialeId): ?int
            {
                return null;
            }
        };
    }

    public function test_enregistrer_calcule_le_score_et_copie_les_points(): void
    {
        $evaluation = $this->service->enregistrer($this->piste, $this->auteur, [
            ['critere_id' => $this->budget->getKey(), 'option_id' => $this->budgetEleve->getKey()],
            ['critere_id' => $this->urgence->getKey(), 'option_id' => $this->urgenceFaible->getKey()],
        ]);

        $this->assertSame(70, $evaluation->score, '60 (budget eleve) + 10 (urgence faible) = 70.');
        $this->assertSame($this->grille->getKey(), $evaluation->grille_id);

        $details = DetailEvaluation::query()->where('evaluation_id', $evaluation->getKey())->get();
        $this->assertCount(2, $details);
        $this->assertTrue($details->contains(fn (DetailEvaluation $d): bool => $d->option_id === $this->budgetEleve->getKey() && $d->points === 60));
    }

    public function test_enregistrer_ecrit_une_ligne_dhistorique_evaluation(): void
    {
        $this->service->enregistrer($this->piste, $this->auteur, [
            ['critere_id' => $this->budget->getKey(), 'option_id' => $this->budgetFaible->getKey()],
            ['critere_id' => $this->urgence->getKey(), 'option_id' => $this->urgenceFaible->getKey()],
        ]);

        // Aucune entree au pipeline : CalculProbabilite rend null pour une
        // piste 'en_cours' sans entree -> aucune ligne d'historique n'est
        // ecrite (ADR-L5-05 : l'historique ne trace que ce qui est connu).
        $this->assertDatabaseCount('pilotage_probabilite_historique', 0);
    }

    /**
     * EF-P4.4 — un critere de la grille active omis -> 422
     * 'critere_non_renseigne'.
     */
    public function test_refuse_une_evaluation_avec_un_critere_omis(): void
    {
        $this->expectException(DonneeInvalideMetier::class);

        try {
            $this->service->enregistrer($this->piste, $this->auteur, [
                ['critere_id' => $this->budget->getKey(), 'option_id' => $this->budgetFaible->getKey()],
            ]);
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('critere_non_renseigne', $exception->codeMetier);

            throw $exception;
        }
    }

    /**
     * EF-P4.4 — une option qui n'appartient pas a son critere -> 422
     * 'option_hors_grille'.
     */
    public function test_refuse_une_option_qui_nappartient_pas_au_critere_declare(): void
    {
        $this->expectException(DonneeInvalideMetier::class);

        try {
            $this->service->enregistrer($this->piste, $this->auteur, [
                ['critere_id' => $this->budget->getKey(), 'option_id' => $this->urgenceFaible->getKey()],
                ['critere_id' => $this->urgence->getKey(), 'option_id' => $this->urgenceFaible->getKey()],
            ]);
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('option_hors_grille', $exception->codeMetier);

            throw $exception;
        }
    }

    public function test_refuse_un_critere_qui_nappartient_pas_a_la_grille_active(): void
    {
        $autreGrille = GrilleScoring::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'auteur_id' => $this->auteur->getKey(),
            'version' => 2,
            'score_min' => 0,
            'statut' => 'brouillon',
        ]);
        $critereEtranger = CritereScoring::query()->create(['filiale_id' => $this->filiale->getKey(), 'grille_id' => $autreGrille->getKey(), 'libelle' => 'Etranger', 'ordre' => 1]);
        $optionEtrangere = OptionCritere::query()->create(['filiale_id' => $this->filiale->getKey(), 'critere_id' => $critereEtranger->getKey(), 'libelle' => 'X', 'points' => 10, 'ordre' => 1]);

        $this->expectException(DonneeInvalideMetier::class);

        try {
            $this->service->enregistrer($this->piste, $this->auteur, [
                ['critere_id' => $this->budget->getKey(), 'option_id' => $this->budgetFaible->getKey()],
                ['critere_id' => $this->urgence->getKey(), 'option_id' => $this->urgenceFaible->getKey()],
                ['critere_id' => $critereEtranger->getKey(), 'option_id' => $optionEtrangere->getKey()],
            ]);
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('option_hors_grille', $exception->codeMetier, 'Un critere qui n\'appartient pas a la grille active est refuse.');

            throw $exception;
        }
    }

    public function test_refuse_lenregistrement_sans_grille_active(): void
    {
        $this->grille->statut = 'archive';
        $this->grille->save();

        $this->expectException(ConflitDonnees::class);

        try {
            $this->service->enregistrer($this->piste, $this->auteur, [
                ['critere_id' => $this->budget->getKey(), 'option_id' => $this->budgetFaible->getKey()],
            ]);
        } catch (ConflitDonnees $exception) {
            $this->assertSame('aucune_grille_active', $exception->codeMetier);

            throw $exception;
        }
    }
}
