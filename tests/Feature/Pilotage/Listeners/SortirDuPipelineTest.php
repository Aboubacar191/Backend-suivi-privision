<?php

namespace Tests\Feature\Pilotage\Listeners;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Events\PistePerdue;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\MotifPerte;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\TransitionStatutPiste;
use Modules\Pilotage\Models\ProbabiliteHistorique;
use Tests\TestCase;

/**
 * RG-P09 — ADR-L5-05 point (5), un seul ecouteur sur les deux evenements de
 * sortie via Modules\Core\Events\Contracts\SortieDePiste.
 * conventions.strategie_tests.test_des_ecouteurs points (a) et (b).
 */
class SortirDuPipelineTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Tiers $tiers;

    private Utilisateur $utilisateur;

    private MotifPerte $motif;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->motif = MotifPerte::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    public function test_module_inactif_ne_fait_rien_et_ne_leve_pas(): void
    {
        $piste = $this->creerPiste();

        app(TransitionStatutPiste::class)->marquerPerdue($piste, $this->motif->getKey(), $this->utilisateur);

        $piste->refresh();
        $this->assertSame('perdue', $piste->statut, "L'action d'origine aboutit meme module inactif.");
        $this->assertDatabaseCount('pilotage.probabilite_historique', 0);
    }

    /**
     * RG-P09 — piste perdue : declencheur 'piste_perdue', probabilite a
     * zero, ca_pondere a zero.
     */
    public function test_piste_perdue_ecrit_declencheur_piste_perdue_avec_probabilite_zero(): void
    {
        $this->activerPilotage();

        $piste = $this->creerPiste();

        app(TransitionStatutPiste::class)->marquerPerdue($piste, $this->motif->getKey(), $this->utilisateur);

        $this->assertDatabaseCount('pilotage.probabilite_historique', 1);
        $ligne = ProbabiliteHistorique::query()->sole();
        $this->assertSame('piste_perdue', $ligne->declencheur);
        $this->assertSame('0.0000', $ligne->probabilite);
        $this->assertSame(0, $ligne->ca_pondere);
    }

    /**
     * RG-P09 — piste abandonnee : MEME ecouteur, declencheur distinct
     * derive de la CLASSE de l'evenement recu.
     */
    public function test_piste_abandonnee_ecrit_declencheur_piste_abandonnee(): void
    {
        $this->activerPilotage();

        $piste = $this->creerPiste();

        app(TransitionStatutPiste::class)->marquerAbandonnee($piste, $this->motif->getKey(), $this->utilisateur);

        $this->assertDatabaseCount('pilotage.probabilite_historique', 1);
        $ligne = ProbabiliteHistorique::query()->sole();
        $this->assertSame('piste_abandonnee', $ligne->declencheur);
        $this->assertSame('0.0000', $ligne->probabilite);
        $this->assertSame(0, $ligne->ca_pondere);
    }

    /**
     * IDEMPOTENCE — un rejeu (tries = 5) reproduit la meme cle naturelle et
     * n'ajoute AUCUNE ligne supplementaire.
     */
    public function test_rejeu_trois_fois_du_meme_evenement_ne_produit_quune_seule_ligne(): void
    {
        $this->activerPilotage();

        $piste = $this->creerPiste();

        $evenement = new PistePerdue(
            pisteId: $piste->getKey(),
            filialeId: $this->filiale->getKey(),
            motifId: $this->motif->getKey(),
            sortieLe: '2026-03-15',
            declencheurUtilisateurId: $this->utilisateur->getKey(),
        );

        event($evenement);
        event($evenement);
        event($evenement);

        // Cinq tentatives produisent une ligne, pas cinq.
        $this->assertDatabaseCount('pilotage.probabilite_historique', 1);
    }

    private function activerPilotage(): void
    {
        ModuleFiliale::query()->create(['filiale_id' => $this->filiale->getKey(), 'module' => 'pilotage', 'actif' => true]);
    }

    private function creerPiste(): Piste
    {
        return Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'porteur_id' => $this->utilisateur->getKey(),
            'statut' => 'en_cours',
        ]);
    }
}
