<?php

namespace Tests\Feature\Pilotage\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\EtapeBareme;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Models\ProbabiliteHistorique;
use Modules\Pilotage\Services\CorrectionProbabiliteBase;
use Modules\Pilotage\Services\HistoriqueProbabilite;
use Tests\TestCase;

/**
 * EF-P3.6 — UNIQUE chemin autorise a modifier entree_pipeline.probabilite_base.
 * PREUVE EXIGEE : le trigger de gel trg_entree_pipeline_gel traduit en 409
 * 'entree_figee', JAMAIS un 500.
 */
class CorrectionProbabiliteBaseTest extends TestCase
{
    use RefreshDatabase;

    private CorrectionProbabiliteBase $service;

    private Filiale $filiale;

    private Utilisateur $responsable;

    private EntreePipeline $entree;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new CorrectionProbabiliteBase(new HistoriqueProbabilite);

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $this->responsable->getKey(),
            'statut' => 'en_cours',
        ]);

        $ligneOffre = LigneOffre::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'libelle' => 'Etudes',
        ]);

        $bareme = BaremeEntree::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'auteur_id' => $this->responsable->getKey(),
            'version' => 1,
            'statut' => 'actif',
            'date_effet' => '2026-01-01',
        ]);

        $etape = EtapeBareme::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'bareme_id' => $bareme->getKey(),
            'rang' => 1,
            'libelle' => 'Qualification',
            'proba_avec_concurrence' => '0.0500',
            'proba_sans_concurrence' => '0.0500',
        ]);

        $this->entree = EntreePipeline::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'ligne_offre_id' => $ligneOffre->getKey(),
            'date_entree' => '2026-09-18',
            'bareme_id' => $bareme->getKey(),
            'etape_bareme_id' => $etape->getKey(),
            'concurrence_a_entree' => 'non',
            'probabilite_base' => '0.0500',
            'plafond' => '0.9000',
            'auteur_id' => $this->responsable->getKey(),
            'montant_estime' => 1_000_000,
        ]);
    }

    /**
     * EF-P3.6 — corrige_par ET motif_correction ecrits par le MEME UPDATE,
     * seule derogation admise par le trigger de gel (ADR-L5-02).
     */
    public function test_corriger_ecrit_probabilite_corrige_par_et_motif_ensemble(): void
    {
        $corrige = $this->service->corriger($this->entree, $this->responsable, '0.1200', 'Reevaluation apres RDV decideur');

        $this->assertSame('0.1200', $corrige->probabilite_base);
        $this->assertSame($this->responsable->getKey(), $corrige->corrige_par);
        $this->assertSame('Reevaluation apres RDV decideur', $corrige->motif_correction);
    }

    public function test_corriger_ecrit_une_ligne_dhistorique_correction_base(): void
    {
        $this->service->corriger($this->entree, $this->responsable, '0.1200', 'Reevaluation apres RDV decideur');

        $ligne = ProbabiliteHistorique::query()
            ->where('piste_id', $this->entree->piste_id)
            ->where('declencheur', 'correction_base')
            ->sole();

        $this->assertSame('0.1200', $ligne->probabilite);
    }

    /**
     * PREUVE EXIGEE — le trigger trg_entree_pipeline_gel refuse une
     * probabilite_base SANS motif (meme via ce service, si un appelant
     * defaillant lui passait une chaine vide) : traduit en 409
     * 'entree_figee', JAMAIS un 500. Le service appelle directement le
     * modele (contournement volontaire, dans ce test, de la regle
     * 'required' de la FormRequest — 422 DE FORME hors de ce perimetre —
     * pour prouver que LE SERVICE, seul, ne laisse jamais fuiter la
     * QueryException brute du trigger).
     */
    public function test_une_correction_sans_motif_reel_rend_409_entree_figee_et_jamais_une_exception_brute(): void
    {
        $exceptionRencontree = null;

        try {
            $this->service->corriger($this->entree, $this->responsable, '0.1200', '');
        } catch (\Throwable $exception) {
            $exceptionRencontree = $exception;
        }

        $this->assertInstanceOf(
            ConflitDonnees::class,
            $exceptionRencontree,
            'Le refus du trigger de gel doit produire UNIQUEMENT ConflitDonnees (409), jamais une QueryException brute qui deviendrait un 500.'
        );
        $this->assertSame('entree_figee', $exceptionRencontree->codeMetier);
        $this->assertSame(409, $exceptionRencontree->render(request())->getStatusCode());

        $this->entree->refresh();
        $this->assertSame('0.0500', $this->entree->probabilite_base, 'La correction refusee ne doit rien avoir ecrit.');
    }
}
