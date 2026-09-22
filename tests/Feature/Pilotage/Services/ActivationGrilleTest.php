<?php

namespace Tests\Feature\Pilotage\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\CritereScoring;
use Modules\Pilotage\Models\GrilleScoring;
use Modules\Pilotage\Models\OptionCritere;
use Modules\Pilotage\Services\ActivationGrille;
use Tests\TestCase;

/**
 * RG-P06, EF-P4.1, EF-P4.2, ADR-L5-04 — validation d'une grille de scoring
 * a l'activation : somme des maxima = exactement 100, score_min <= 99, au
 * moins deux options par critere.
 */
class ActivationGrilleTest extends TestCase
{
    use RefreshDatabase;

    private ActivationGrille $service;

    private Filiale $filiale;

    private Utilisateur $auteur;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new ActivationGrille;

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    private function creerBrouillon(): GrilleScoring
    {
        return GrilleScoring::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'auteur_id' => $this->auteur->getKey(),
            'version' => 1,
            'score_min' => 0,
            'statut' => 'brouillon',
        ]);
    }

    private function ajouterCritere(GrilleScoring $grille, int $ordre, string $libelle): CritereScoring
    {
        return CritereScoring::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'grille_id' => $grille->getKey(),
            'libelle' => $libelle,
            'ordre' => $ordre,
        ]);
    }

    private function ajouterOption(CritereScoring $critere, int $ordre, int $points, string $libelle = 'Option'): OptionCritere
    {
        return OptionCritere::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'critere_id' => $critere->getKey(),
            'libelle' => "{$libelle} {$ordre}",
            'points' => $points,
            'ordre' => $ordre,
        ]);
    }

    /**
     * RG-P06 — somme des maxima = 100 EXACTEMENT, somme des minima ecrite
     * dans score_min.
     */
    public function test_active_une_grille_dont_la_somme_des_maxima_vaut_exactement_100(): void
    {
        $grille = $this->creerBrouillon();

        $budget = $this->ajouterCritere($grille, 1, 'Budget');
        $this->ajouterOption($budget, 1, 0);
        $this->ajouterOption($budget, 2, 60);

        $urgence = $this->ajouterCritere($grille, 2, 'Urgence');
        $this->ajouterOption($urgence, 1, 10);
        $this->ajouterOption($urgence, 2, 40);

        $active = $this->service->activer($grille, $this->auteur);

        $this->assertSame('actif', $active->statut);
        $this->assertSame(10, $active->score_min, 'score_min = somme des minima (0 + 10).');
    }

    /**
     * RG-P06 — somme des maxima <> 100 (ici 97) refusee, ecart NOMME dans
     * le message.
     */
    public function test_refuse_une_grille_dont_la_somme_des_maxima_vaut_97(): void
    {
        $grille = $this->creerBrouillon();

        $critere = $this->ajouterCritere($grille, 1, 'Unique');
        $this->ajouterOption($critere, 1, 0);
        $this->ajouterOption($critere, 2, 97);

        $this->expectException(DonneeInvalideMetier::class);
        $this->expectExceptionMessage('97');

        try {
            $this->service->activer($grille, $this->auteur);
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('somme_maxima_invalide', $exception->codeMetier);

            throw $exception;
        }
    }

    /**
     * RG-P06 — somme des maxima <> 100 (ici 103) refusee.
     */
    public function test_refuse_une_grille_dont_la_somme_des_maxima_vaut_103(): void
    {
        $grille = $this->creerBrouillon();

        $budget = $this->ajouterCritere($grille, 1, 'Budget');
        $this->ajouterOption($budget, 1, 0);
        $this->ajouterOption($budget, 2, 60);

        $urgence = $this->ajouterCritere($grille, 2, 'Urgence');
        $this->ajouterOption($urgence, 1, 0);
        $this->ajouterOption($urgence, 2, 43);

        $this->expectException(DonneeInvalideMetier::class);

        try {
            $this->service->activer($grille, $this->auteur);
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('somme_maxima_invalide', $exception->codeMetier);

            throw $exception;
        }
    }

    /**
     * ADR-L5-04, RG-P06 — GRILLE DEGENEREE : somme des maxima = 100 (passe
     * le premier controle) MAIS somme des minima = 100 AUSSI, parce que
     * l'unique critere porte deux options de MEME valeur (100 et 100) : le
     * score ne peut alors jamais varier, et 100 - score_min = 0 ferait
     * diviser par zero dans RG-P08. Refusee en 422 'grille_degeneree' AVANT
     * meme d'atteindre CalculProbabilite (qui s'en protege quand meme,
     * ADR-L5-01, troisieme filet).
     */
    public function test_refuse_une_grille_degeneree_dont_la_somme_des_minima_atteint_100(): void
    {
        $grille = $this->creerBrouillon();

        $critere = $this->ajouterCritere($grille, 1, 'Unique');
        $this->ajouterOption($critere, 1, 100);
        $this->ajouterOption($critere, 2, 100);

        $this->expectException(DonneeInvalideMetier::class);

        try {
            $this->service->activer($grille, $this->auteur);
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('grille_degeneree', $exception->codeMetier);

            throw $exception;
        }
    }

    /**
     * ADR-L5-04, AMB-L5-05a — un critere a MOINS DE DEUX options ne
     * discrimine rien : refuse a l'activation.
     */
    public function test_refuse_un_critere_a_option_unique(): void
    {
        $grille = $this->creerBrouillon();

        $budget = $this->ajouterCritere($grille, 1, 'Budget');
        $this->ajouterOption($budget, 1, 60);

        $urgence = $this->ajouterCritere($grille, 2, 'Urgence');
        $this->ajouterOption($urgence, 1, 0);
        $this->ajouterOption($urgence, 2, 40);

        $this->expectException(DonneeInvalideMetier::class);

        try {
            $this->service->activer($grille, $this->auteur);
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('critere_non_renseigne', $exception->codeMetier);

            throw $exception;
        }
    }

    /**
     * ADR-L5-04 — un critere SANS AUCUNE option est refuse par la meme
     * regle (moins de deux options).
     */
    public function test_refuse_un_critere_sans_aucune_option(): void
    {
        $grille = $this->creerBrouillon();
        $this->ajouterCritere($grille, 1, 'Vide');

        $this->expectException(DonneeInvalideMetier::class);

        try {
            $this->service->activer($grille, $this->auteur);
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('critere_non_renseigne', $exception->codeMetier);

            throw $exception;
        }
    }
}
