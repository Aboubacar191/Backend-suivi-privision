<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\CascadeCalculee;
use Modules\Pilotage\Models\HypotheseLigne;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Services\CalculCascade;
use Modules\Pilotage\Services\CycleVieJeuHypotheses;
use Modules\Pilotage\Services\EnregistrementCascade;
use Tests\TestCase;

/**
 * ADR-L6-04, EF-P6.5, RG-P14 — GARDIEN DES QUATRE TRANSITIONS, et le seul :
 * brouillon -> en_validation ; en_validation -> actif (RG-P14, valideur
 * obligatoire) ; en_validation -> brouillon (refus) ; actif -> archive
 * (a l'activation du jeu qui lui succede, AVANT elle, ADR-L6-02).
 */
class CycleVieJeuHypothesesTest extends TestCase
{
    use RefreshDatabase;

    private CycleVieJeuHypotheses $service;

    private Filiale $filiale;

    private Utilisateur $dgFiliale;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new CycleVieJeuHypotheses(new EnregistrementCascade(new CalculCascade));

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->dgFiliale = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    private function creerJeuBrouillonAvecLignesCompletes(): JeuHypotheses
    {
        $jeu = JeuHypotheses::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'date_debut' => '2026-01-01',
            'date_fin' => '2026-12-31',
        ]);

        $ligneOffre = LigneOffre::query()->create(['filiale_id' => $this->filiale->getKey(), 'libelle' => 'Etudes']);

        HypotheseLigne::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'jeu_id' => $jeu->getKey(),
            'ligne_offre_id' => $ligneOffre->getKey(),
            'part' => '1.0000',
            'ticket_moyen' => 10_000_000,
        ]);

        return $jeu;
    }

    public function test_soumettre_fait_passer_un_brouillon_en_validation(): void
    {
        $jeu = $this->creerJeuBrouillonAvecLignesCompletes();

        $jeu = $this->service->soumettre($jeu);

        $this->assertSame('en_validation', $jeu->statut);
    }

    public function test_soumettre_un_jeu_qui_nest_pas_brouillon_est_refuse(): void
    {
        $jeu = $this->creerJeuBrouillonAvecLignesCompletes();
        $jeu = $this->service->soumettre($jeu);

        $this->expectException(ConflitDonnees::class);

        try {
            $this->service->soumettre($jeu);
        } catch (ConflitDonnees $exception) {
            $this->assertSame('transition_interdite', $exception->codeMetier);

            throw $exception;
        }
    }

    public function test_valider_avec_approuve_active_le_jeu_et_fige_la_cascade(): void
    {
        $jeu = $this->creerJeuBrouillonAvecLignesCompletes();
        $jeu = $this->service->soumettre($jeu);

        $jeu = $this->service->valider($jeu, $this->dgFiliale, 'approuve');

        $this->assertSame('actif', $jeu->statut);
        $this->assertSame($this->dgFiliale->getKey(), $jeu->valide_par);
        $this->assertNotNull($jeu->valide_at);
        $this->assertGreaterThan(0, CascadeCalculee::query()->where('jeu_id', $jeu->getKey())->count());
    }

    public function test_valider_avec_rejete_ramene_le_jeu_en_brouillon(): void
    {
        $jeu = $this->creerJeuBrouillonAvecLignesCompletes();
        $jeu = $this->service->soumettre($jeu);

        $jeu = $this->service->valider($jeu, $this->dgFiliale, 'rejete');

        $this->assertSame('brouillon', $jeu->statut);
        $this->assertNull($jeu->valide_par);
    }

    public function test_valider_un_jeu_qui_nest_pas_en_validation_est_refuse(): void
    {
        $jeu = $this->creerJeuBrouillonAvecLignesCompletes();

        $this->expectException(ConflitDonnees::class);

        try {
            $this->service->valider($jeu, $this->dgFiliale, 'approuve');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('transition_interdite', $exception->codeMetier);

            throw $exception;
        }
    }

    /**
     * EF-P6.6, ADR-L6-02, ADR-L6-04 : l'activation d'une REVISION archive
     * D'ABORD le jeu qu'elle revise (revision_de_id), DANS LA MEME
     * TRANSACTION et AVANT sa propre activation — sans quoi la contrainte
     * d'exclusion (RG-P14) refuserait le chevauchement des deux periodes
     * actives identiques.
     */
    public function test_activer_une_revision_archive_dabord_le_jeu_revise_puis_active_la_revision(): void
    {
        $ancien = $this->creerJeuBrouillonAvecLignesCompletes();
        $ancien = $this->service->soumettre($ancien);
        $ancien = $this->service->valider($ancien, $this->dgFiliale, 'approuve');

        $revision = JeuHypotheses::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'date_debut' => $ancien->date_debut->toDateString(),
            'date_fin' => $ancien->date_fin->toDateString(),
            'revision_de_id' => $ancien->getKey(),
        ]);
        $ligneOffre = LigneOffre::query()->create(['filiale_id' => $this->filiale->getKey(), 'libelle' => 'Conseil']);
        HypotheseLigne::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'jeu_id' => $revision->getKey(),
            'ligne_offre_id' => $ligneOffre->getKey(),
            'part' => '1.0000',
            'ticket_moyen' => 5_000_000,
        ]);
        $revision = $this->service->soumettre($revision);

        $revision = $this->service->valider($revision, $this->dgFiliale, 'approuve');

        $ancien->refresh();

        $this->assertSame('archive', $ancien->statut);
        $this->assertSame('actif', $revision->statut);
    }

    /**
     * FIX-L6-08 — PREUVE HORS HTTP : ARB-L6-02/03 ('periode_chevauchante')
     * doit s'appliquer pour TOUT appelant de CycleVieJeuHypotheses::valider(),
     * pas seulement lorsque la requete transite par HypothesesController.
     * Avant ce deplacement, ce controle vivait dans le controleur : aucun
     * test n'appelait le service directement pour le verifier.
     */
    public function test_valider_refuse_le_chevauchement_de_deux_jeux_actifs_sans_passer_par_http(): void
    {
        $premier = $this->creerJeuBrouillonAvecLignesCompletes();
        $premier = $this->service->soumettre($premier);
        $premier = $this->service->valider($premier, $this->dgFiliale, 'approuve');

        $this->assertSame('actif', $premier->statut);

        $second = JeuHypotheses::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'date_debut' => '2026-06-01',
            'date_fin' => '2027-05-31',
        ]);
        $ligneOffre = LigneOffre::query()->create(['filiale_id' => $this->filiale->getKey(), 'libelle' => 'Conseil chevauchant']);
        HypotheseLigne::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'jeu_id' => $second->getKey(),
            'ligne_offre_id' => $ligneOffre->getKey(),
            'part' => '1.0000',
            'ticket_moyen' => 5_000_000,
        ]);
        $second = $this->service->soumettre($second);

        $this->expectException(DonneeInvalideMetier::class);

        try {
            $this->service->valider($second, $this->dgFiliale, 'approuve');
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('periode_chevauchante', $exception->codeMetier);

            throw $exception;
        }
    }
}
