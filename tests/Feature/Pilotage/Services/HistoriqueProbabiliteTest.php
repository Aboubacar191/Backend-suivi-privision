<?php

namespace Tests\Feature\Pilotage\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\ProbabiliteHistorique;
use Modules\Pilotage\Services\HistoriqueProbabilite;
use Tests\TestCase;

/**
 * EF-P5.7, ADR-L5-05 — SEUL ECRIVAIN de pilotage.probabilite_historique.
 * seuils_qualite.ecrivains_de_probabilite_historique = 1 (seuil exact).
 */
class HistoriqueProbabiliteTest extends TestCase
{
    use RefreshDatabase;

    private HistoriqueProbabilite $service;

    private Filiale $filiale;

    private Piste $piste;

    private Utilisateur $utilisateur;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new HistoriqueProbabilite;

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $this->utilisateur->getKey(),
        ]);
    }

    public function test_enregistrer_cree_une_ligne(): void
    {
        $ligne = $this->service->enregistrer(
            filialeId: $this->filiale->getKey(),
            pisteId: $this->piste->getKey(),
            date: '2026-03-15',
            probabilite: '0.5797',
            score: 74,
            valeurPiste: 2_500_000,
            caPondere: 1_449_000,
            declencheur: 'devis_emis',
            auteurId: $this->utilisateur->getKey(),
        );

        $this->assertDatabaseCount('pilotage.probabilite_historique', 1);
        $this->assertSame('0.5797', $ligne->probabilite);
        $this->assertSame(74, $ligne->score);
    }

    /**
     * IDEMPOTENCE — upsert sur la cle naturelle (piste_id, declencheur,
     * date) : un second appel avec la meme cle MET A JOUR, il ne duplique
     * jamais.
     */
    public function test_enregistrer_de_nouveau_avec_la_meme_cle_naturelle_met_a_jour_sans_dupliquer(): void
    {
        $this->service->enregistrer(
            filialeId: $this->filiale->getKey(),
            pisteId: $this->piste->getKey(),
            date: '2026-03-15',
            probabilite: '0.5000',
            score: 60,
            valeurPiste: 1_000_000,
            caPondere: 500_000,
            declencheur: 'devis_emis',
            auteurId: $this->utilisateur->getKey(),
        );

        $this->service->enregistrer(
            filialeId: $this->filiale->getKey(),
            pisteId: $this->piste->getKey(),
            date: '2026-03-15',
            probabilite: '0.6000',
            score: 70,
            valeurPiste: 1_000_000,
            caPondere: 600_000,
            declencheur: 'devis_emis',
            auteurId: $this->utilisateur->getKey(),
        );

        // Meme cle naturelle : une ligne, pas deux.
        $this->assertDatabaseCount('pilotage.probabilite_historique', 1);
        $ligne = ProbabiliteHistorique::query()->sole();
        $this->assertSame('0.6000', $ligne->probabilite, 'La derniere ecriture doit prevaloir.');
    }

    public function test_une_cle_naturelle_differente_produit_une_seconde_ligne(): void
    {
        $this->service->enregistrer(
            filialeId: $this->filiale->getKey(),
            pisteId: $this->piste->getKey(),
            date: '2026-03-15',
            probabilite: '0.5797',
            score: 74,
            valeurPiste: 2_500_000,
            caPondere: 1_449_000,
            declencheur: 'devis_emis',
            auteurId: $this->utilisateur->getKey(),
        );

        $this->service->enregistrer(
            filialeId: $this->filiale->getKey(),
            pisteId: $this->piste->getKey(),
            date: '2026-03-20',
            probabilite: '1.0000',
            score: null,
            valeurPiste: 2_500_000,
            caPondere: 2_500_000,
            declencheur: 'devis_accepte',
            auteurId: $this->utilisateur->getKey(),
        );

        $this->assertDatabaseCount('pilotage.probabilite_historique', 2);
    }

    /**
     * ADR-L5-01 — arrondi au demi superieur, arithmetique entiere.
     */
    public function test_capondere_arrondit_au_demi_superieur(): void
    {
        // 1 x 0,5000 = 0,5 exactement -> arrondi a 1.
        $this->assertSame(1, HistoriqueProbabilite::caPondere(1, '0.5000'));
        // 3 x 0,5000 = 1,5 exactement -> arrondi a 2.
        $this->assertSame(2, HistoriqueProbabilite::caPondere(3, '0.5000'));
        // 2 500 000 x 0,5797 = 1 449 250 exactement, aucun arrondi necessaire.
        $this->assertSame(1_449_250, HistoriqueProbabilite::caPondere(2_500_000, '0.5797'));
        $this->assertSame(0, HistoriqueProbabilite::caPondere(2_500_000, '0.0000'));
        $this->assertSame(2_500_000, HistoriqueProbabilite::caPondere(2_500_000, '1.0000'));
    }
}
