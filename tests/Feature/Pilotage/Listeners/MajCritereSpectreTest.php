<?php

namespace Tests\Feature\Pilotage\Listeners;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Events\SpectreMisAJour;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Tests\TestCase;

/**
 * RG-P06 — ADR-L5-05 point (6), ADR-L5-06 (le preremplissage est calcule EN
 * PULL, jamais materialise ici).
 * conventions.strategie_tests.test_des_ecouteurs points (a) et (f).
 */
class MajCritereSpectreTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Tiers $tiers;

    private Utilisateur $utilisateur;

    private Piste $piste;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'porteur_id' => $this->utilisateur->getKey(),
            'statut' => 'en_cours',
        ]);
    }

    public function test_module_inactif_ne_fait_rien_et_ne_leve_pas(): void
    {
        event($this->evenement());

        $this->assertDatabaseCount('pilotage_probabilite_historique', 0);
    }

    /**
     * PROPRIETE TESTEE EXPLICITEMENT (ADR-L5-05, ADR-L5-06) : cet ecouteur
     * ne persiste RIEN, meme module actif — le preremplissage se calcule EN
     * PULL, a la demande d'un formulaire d'evaluation.
     */
    public function test_module_actif_ne_persiste_rien(): void
    {
        ModuleFiliale::query()->create(['filiale_id' => $this->filiale->getKey(), 'module' => 'pilotage', 'actif' => true]);

        event($this->evenement());

        $this->assertDatabaseCount('pilotage_probabilite_historique', 0);
        $this->assertDatabaseCount('pilotage_evaluation', 0);
        $this->assertDatabaseCount('pilotage_entree_pipeline', 0);
    }

    private function evenement(): SpectreMisAJour
    {
        return new SpectreMisAJour(
            pisteId: $this->piste->getKey(),
            filialeId: $this->filiale->getKey(),
            couverture: '0.7100',
            calculeLe: now()->toISOString(),
            declencheurUtilisateurId: $this->utilisateur->getKey(),
        );
    }
}
