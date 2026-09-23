<?php

namespace Tests\Feature\Pilotage\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Jobs\CalculerSuiviPeriode;
use Modules\Pilotage\Models\JeuHypotheses;
use Tests\TestCase;

/**
 * ADR-L6-07 — la commande NE CALCULE RIEN : elle DISPATCHE un job par
 * couple (filiale, jeu actif) dont le module pilotage est actif.
 */
class CalculerSuiviPeriodeCommandTest extends TestCase
{
    use RefreshDatabase;

    private function activerPilotage(Filiale $filiale): void
    {
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'pilotage', 'actif' => true]);
    }

    private function creerJeuActif(Filiale $filiale, ?string $dateDebut = null, ?string $dateFin = null): JeuHypotheses
    {
        $valideur = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);

        return JeuHypotheses::factory()->actif()->create([
            'filiale_id' => $filiale->getKey(),
            'valide_par' => $valideur->getKey(),
            'date_debut' => $dateDebut ?? '2026-01-01',
            'date_fin' => $dateFin ?? '2026-06-30',
        ]);
    }

    public function test_dispatche_un_job_par_jeu_actif_dont_le_module_est_actif(): void
    {
        Queue::fake();

        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        $this->activerPilotage($filialeA);
        $this->activerPilotage($filialeB);

        $jeuA = $this->creerJeuActif($filialeA);
        $jeuB = $this->creerJeuActif($filialeB);

        $this->artisan('pilotage:calculer-suivi-periode')->assertSuccessful();

        Queue::assertPushed(CalculerSuiviPeriode::class, 2);
        Queue::assertPushed(CalculerSuiviPeriode::class, fn (CalculerSuiviPeriode $job) => $job->filialeId === $filialeA->getKey() && $job->jeuId === $jeuA->getKey());
        Queue::assertPushed(CalculerSuiviPeriode::class, fn (CalculerSuiviPeriode $job) => $job->filialeId === $filialeB->getKey() && $job->jeuId === $jeuB->getKey());
    }

    public function test_ne_dispatche_rien_pour_une_filiale_dont_le_module_pilotage_est_inactif(): void
    {
        Queue::fake();

        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'pilotage', 'actif' => false]);
        $this->creerJeuActif($filiale);

        $this->artisan('pilotage:calculer-suivi-periode')->assertSuccessful();

        Queue::assertNotPushed(CalculerSuiviPeriode::class);
    }

    public function test_ne_dispatche_rien_pour_un_jeu_non_actif(): void
    {
        Queue::fake();

        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $this->activerPilotage($filiale);
        JeuHypotheses::factory()->create(['filiale_id' => $filiale->getKey()]);

        $this->artisan('pilotage:calculer-suivi-periode')->assertSuccessful();

        Queue::assertNotPushed(CalculerSuiviPeriode::class);
    }

    public function test_loption_filiale_restreint_le_dispatch_a_la_filiale_ciblee(): void
    {
        Queue::fake();

        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        $this->activerPilotage($filialeA);
        $this->activerPilotage($filialeB);

        $jeuA = $this->creerJeuActif($filialeA);
        $this->creerJeuActif($filialeB);

        $this->artisan('pilotage:calculer-suivi-periode', ['--filiale' => $filialeA->getKey()])->assertSuccessful();

        Queue::assertPushed(CalculerSuiviPeriode::class, 1);
        Queue::assertPushed(CalculerSuiviPeriode::class, fn (CalculerSuiviPeriode $job) => $job->filialeId === $filialeA->getKey() && $job->jeuId === $jeuA->getKey());
    }

    public function test_loption_jeu_restreint_le_dispatch_au_jeu_cible(): void
    {
        Queue::fake();

        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $this->activerPilotage($filiale);

        $jeuVise = $this->creerJeuActif($filiale, '2026-01-01', '2026-03-31');
        $this->creerJeuActif($filiale, '2026-04-01', '2026-06-30');

        $this->artisan('pilotage:calculer-suivi-periode', ['--jeu' => $jeuVise->getKey()])->assertSuccessful();

        Queue::assertPushed(CalculerSuiviPeriode::class, 1);
    }
}
