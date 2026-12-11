<?php

namespace Tests\Feature\Pilotage\Listeners;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\TransitionStatutPiste;
use Tests\TestCase;

/**
 * RG-P03 — ADR-L5-05 point (1), AMB-L5-01.
 * conventions.strategie_tests.test_des_ecouteurs points (a) et (f).
 */
class OuvrirEntreePipelineTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Tiers $tiers;

    private Utilisateur $utilisateur;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    public function test_module_inactif_ne_fait_rien_et_ne_leve_pas(): void
    {
        // Aucune ligne core_module_filiale : ActivationModule::estActif rend
        // false (RGL1-02, « une ligne absente vaut inactive »).
        $piste = $this->creerPisteQualifiable();

        app(TransitionStatutPiste::class)->qualifier($piste, $this->utilisateur);

        $piste->refresh();
        $this->assertSame('en_cours', $piste->statut, "L'action d'origine aboutit meme module inactif.");
        $this->assertDatabaseCount('pilotage_entree_pipeline', 0);
    }

    /**
     * PROPRIETE TESTEE EXPLICITEMENT (ADR-L5-05) : cet ecouteur n'insere
     * JAMAIS de ligne, y compris module actif — la file d'attente d'entree
     * est un ensemble DERIVE, jamais materialise ici.
     */
    public function test_module_actif_ninsere_aucune_ligne_dans_entree_pipeline(): void
    {
        $this->activerPilotage();

        $piste = $this->creerPisteQualifiable();

        app(TransitionStatutPiste::class)->qualifier($piste, $this->utilisateur);

        $piste->refresh();
        $this->assertSame('en_cours', $piste->statut);
        // OuvrirEntreePipeline n'insere jamais (arbitrage MOA AMB-L5-01).
        $this->assertDatabaseCount('pilotage_entree_pipeline', 0);
        $this->assertDatabaseCount('pilotage_probabilite_historique', 0);
    }

    private function activerPilotage(): void
    {
        ModuleFiliale::query()->create(['filiale_id' => $this->filiale->getKey(), 'module' => 'pilotage', 'actif' => true]);
    }

    private function creerPisteQualifiable(): Piste
    {
        return Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'porteur_id' => $this->utilisateur->getKey(),
            'statut' => 'qualification',
        ]);
    }
}
