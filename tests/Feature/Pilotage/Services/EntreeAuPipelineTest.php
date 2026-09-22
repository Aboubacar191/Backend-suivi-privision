<?php

namespace Tests\Feature\Pilotage\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\EtapeBareme;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Models\ProbabiliteHistorique;
use Modules\Pilotage\Services\EntreeAuPipeline;
use Modules\Pilotage\Services\HistoriqueProbabilite;
use Tests\TestCase;

/**
 * RG-P03, RG-P04, RG-P05, EF-P3.4 — Pilotage\Services\EntreeAuPipeline.
 * PREUVE EXIGEE : la collision d'entree (UNIQUE (piste_id)) rend 409
 * 'entree_deja_ouverte', JAMAIS un 500 — meme patron que
 * Suivi\Services\AffectationCompte::creerUneLigne, generalise ici.
 */
class EntreeAuPipelineTest extends TestCase
{
    use RefreshDatabase;

    private EntreeAuPipeline $service;

    private Filiale $filiale;

    private Utilisateur $auteur;

    private LigneOffre $ligneOffre;

    private BaremeEntree $baremeActif;

    private EtapeBareme $premiereEtape;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new EntreeAuPipeline(new HistoriqueProbabilite);

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $this->ligneOffre = LigneOffre::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'libelle' => 'Etudes',
            'actif' => true,
        ]);

        $this->baremeActif = BaremeEntree::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'auteur_id' => $this->auteur->getKey(),
            'version' => 1,
            'statut' => 'actif',
            'date_effet' => '2026-01-01',
        ]);

        $this->premiereEtape = EtapeBareme::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'bareme_id' => $this->baremeActif->getKey(),
            'rang' => 1,
            'libelle' => 'Qualification',
            'proba_avec_concurrence' => '0.0500',
            'proba_sans_concurrence' => '0.1000',
        ]);

        EtapeBareme::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'bareme_id' => $this->baremeActif->getKey(),
            'rang' => 2,
            'libelle' => 'Negociation',
            'proba_avec_concurrence' => '0.7000',
            'proba_sans_concurrence' => '0.9000',
        ]);
    }

    private function creerPiste(string $statut = 'en_cours', string $concurrence = 'oui'): Piste
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        return Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $this->auteur->getKey(),
            'statut' => $statut,
            'concurrence' => $concurrence,
        ]);
    }

    /**
     * RG-P04 — probabilite_base COPIEE depuis l'ETAPE CHOISIE (premiereEtape,
     * colonne avec_concurrence puisque concurrence = 'oui') ; plafond COPIE
     * depuis la DERNIERE etape du bareme, MEME colonne. RG-P05 —
     * concurrence_a_entree COPIEE de core.piste.concurrence.
     */
    public function test_ouvrir_copie_la_base_de_letape_choisie_et_le_plafond_de_la_derniere_etape(): void
    {
        $piste = $this->creerPiste(concurrence: 'oui');

        $entree = $this->service->ouvrir($piste, $this->auteur, $this->ligneOffre->getKey(), $this->premiereEtape->getKey(), 1_000_000);

        $this->assertSame('0.0500', $entree->probabilite_base, 'Base = etape CHOISIE (rang 1), colonne avec_concurrence.');
        $this->assertSame('0.7000', $entree->plafond, 'Plafond = DERNIERE etape (rang 2), colonne avec_concurrence.');
        $this->assertSame('oui', $entree->concurrence_a_entree);
        $this->assertSame($this->baremeActif->getKey(), $entree->bareme_id);
        $this->assertSame($this->premiereEtape->getKey(), $entree->etape_bareme_id);
    }

    public function test_ouvrir_utilise_la_colonne_sans_concurrence_quand_la_piste_nest_pas_concurrencee(): void
    {
        $piste = $this->creerPiste(concurrence: 'non');

        $entree = $this->service->ouvrir($piste, $this->auteur, $this->ligneOffre->getKey(), $this->premiereEtape->getKey(), 1_000_000);

        $this->assertSame('0.1000', $entree->probabilite_base);
        $this->assertSame('0.9000', $entree->plafond);
    }

    /**
     * Une premiere ligne d'historique 'entree_pipeline' est ecrite, avec
     * la probabilite de base (aucune evaluation n'existe encore).
     */
    public function test_ouvrir_ecrit_une_ligne_dhistorique_entree_pipeline(): void
    {
        $piste = $this->creerPiste();

        $this->service->ouvrir($piste, $this->auteur, $this->ligneOffre->getKey(), $this->premiereEtape->getKey(), 2_000_000);

        $ligne = ProbabiliteHistorique::query()->where('piste_id', $piste->getKey())->sole();
        $this->assertSame('entree_pipeline', $ligne->declencheur);
        $this->assertSame('0.0500', $ligne->probabilite);
        $this->assertSame(2_000_000, $ligne->valeur_piste);
    }

    public function test_refuse_une_piste_qui_nest_pas_en_cours(): void
    {
        $piste = $this->creerPiste(statut: 'qualification');

        $this->expectException(ConflitDonnees::class);

        try {
            $this->service->ouvrir($piste, $this->auteur, $this->ligneOffre->getKey(), $this->premiereEtape->getKey(), 1_000_000);
        } catch (ConflitDonnees $exception) {
            $this->assertSame('piste_non_qualifiee', $exception->codeMetier);

            throw $exception;
        }
    }

    public function test_refuse_une_etape_dun_bareme_non_actif(): void
    {
        $piste = $this->creerPiste();

        $baremeBrouillon = BaremeEntree::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'auteur_id' => $this->auteur->getKey(),
            'version' => 2,
            'statut' => 'brouillon',
        ]);
        $etapeBrouillon = EtapeBareme::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'bareme_id' => $baremeBrouillon->getKey(),
            'rang' => 1,
            'libelle' => 'Qualification',
            'proba_avec_concurrence' => '0.0500',
            'proba_sans_concurrence' => '0.0500',
        ]);

        $this->expectException(ConflitDonnees::class);

        try {
            $this->service->ouvrir($piste, $this->auteur, $this->ligneOffre->getKey(), $etapeBrouillon->getKey(), 1_000_000);
        } catch (ConflitDonnees $exception) {
            $this->assertSame('aucun_bareme_actif', $exception->codeMetier);

            throw $exception;
        }
    }

    public function test_refuse_une_ligne_doffre_inactive(): void
    {
        $piste = $this->creerPiste();

        $ligneInactive = LigneOffre::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'libelle' => 'Facilitation',
            'actif' => false,
        ]);

        $this->expectException(DonneeInvalideMetier::class);

        try {
            $this->service->ouvrir($piste, $this->auteur, $ligneInactive->getKey(), $this->premiereEtape->getKey(), 1_000_000);
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('ligne_offre_inactive', $exception->codeMetier);

            throw $exception;
        }
    }

    /**
     * PREUVE EXIGEE — RG-P04, UNIQUE (piste_id) : une SECONDE entree sur la
     * MEME piste est refusee en 409 'entree_deja_ouverte', et la piste
     * garde EXACTEMENT une entree. AUCUNE exception non traduite ne doit
     * fuiter (donc jamais un 500 cote HTTP, hors perimetre de cette
     * mission, mais c'est CE service qui porte la traduction).
     */
    public function test_une_seconde_entree_sur_la_meme_piste_rend_409_entree_deja_ouverte_et_jamais_une_exception_brute(): void
    {
        $piste = $this->creerPiste();

        $this->service->ouvrir($piste, $this->auteur, $this->ligneOffre->getKey(), $this->premiereEtape->getKey(), 1_000_000);

        $exceptionRencontree = null;

        try {
            $this->service->ouvrir($piste, $this->auteur, $this->ligneOffre->getKey(), $this->premiereEtape->getKey(), 3_000_000);
        } catch (\Throwable $exception) {
            $exceptionRencontree = $exception;
        }

        $this->assertInstanceOf(
            ConflitDonnees::class,
            $exceptionRencontree,
            'La collision doit produire UNIQUEMENT ConflitDonnees (409), jamais une QueryException brute qui deviendrait un 500.'
        );
        $this->assertSame('entree_deja_ouverte', $exceptionRencontree->codeMetier);
        $this->assertSame(409, $exceptionRencontree->render(request())->getStatusCode());

        $this->assertDatabaseCount('pilotage.entree_pipeline', 1);
    }
}
