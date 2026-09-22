<?php

namespace Tests\Feature\Pilotage\Listeners;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\EnregistrementActivite;
use Tests\TestCase;

/**
 * RG-P12 — ADR-L5-05 point (2).
 * conventions.strategie_tests.test_des_ecouteurs points (a), (d) et (f).
 */
class EvaluerRdvQualifieTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Tiers $tiers;

    private TypeActivite $type;

    private Utilisateur $utilisateur;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->type = TypeActivite::factory()->create(['filiale_id' => $this->filiale->getKey(), 'compte_rdv' => true]);
        $this->utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    public function test_module_inactif_ne_fait_rien_et_ne_leve_pas(): void
    {
        $piste = $this->creerPiste();

        $activite = app(EnregistrementActivite::class)->enregistrer(
            $this->donneesActivite($piste),
            $this->filiale->getKey(),
            $this->utilisateur,
        );

        $this->assertNotNull($activite->getKey(), "L'action d'origine aboutit meme module inactif.");
    }

    /**
     * RG-P12, docs/architecture.md ligne 49 : « ne fait rien si pisteId est
     * null » (prospection amont sans piste).
     */
    public function test_activite_sans_piste_ne_fait_rien_et_ne_leve_pas(): void
    {
        $this->activerPilotage();

        $activite = app(EnregistrementActivite::class)->enregistrer(
            [
                'tiers_id' => $this->tiers->getKey(),
                'type_activite_id' => $this->type->getKey(),
                'date_heure' => now()->subHour(),
                'objet' => 'Prospection amont sans piste',
            ],
            $this->filiale->getKey(),
            $this->utilisateur,
        );

        $this->assertNotNull($activite->getKey());
        $this->assertNull($activite->piste_id);
    }

    /**
     * PROPRIETE TESTEE EXPLICITEMENT (ADR-L5-05) : cet ecouteur ne persiste
     * RIEN, meme quand le RDV est effectivement qualifie (RG-P12).
     */
    public function test_module_actif_ne_persiste_rien(): void
    {
        $this->activerPilotage();

        $piste = $this->creerPiste();

        $activite = app(EnregistrementActivite::class)->enregistrer(
            $this->donneesActivite($piste),
            $this->filiale->getKey(),
            $this->utilisateur,
        );

        $this->assertNotNull($activite->getKey());
        $this->assertDatabaseCount('pilotage.probabilite_historique', 0);
        $this->assertDatabaseCount('pilotage.entree_pipeline', 0);
        $this->assertDatabaseCount('pilotage.evaluation', 0);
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

    /**
     * @return array<string, mixed>
     */
    private function donneesActivite(Piste $piste): array
    {
        return [
            'piste_id' => $piste->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'type_activite_id' => $this->type->getKey(),
            'date_heure' => now()->subHour(),
            'objet' => 'RDV de qualification',
        ];
    }
}
