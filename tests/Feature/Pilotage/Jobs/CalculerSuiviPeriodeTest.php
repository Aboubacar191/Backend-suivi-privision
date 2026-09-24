<?php

namespace Tests\Feature\Pilotage\Jobs;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Modules\Core\Contracts\EmetteurNotification;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\ActivationModule;
use Modules\Core\Services\ResolutionDestinataires;
use Modules\Pilotage\Jobs\CalculerSuiviPeriode;
use Modules\Pilotage\Models\HypotheseLigne;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Models\SuiviPeriode;
use Modules\Pilotage\Services\SuiviDePeriode;
use Tests\TestCase;

/**
 * ADR-L6-07 — TEST DE CLOISONNEMENT CONSOLE, BLOQUANT (conventions.
 * strategie_tests.test_du_cloisonnement_console) : sans utilisateur
 * authentifie, le Global Scope FiltragePerimetreFiliale NE FILTRE PAS. Le
 * job doit se cloisonner LUI-MEME, sur son propre filiale_id.
 */
class CalculerSuiviPeriodeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-03-15'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * L7b -- CalculerSuiviPeriode::handle() porte desormais deux parametres
     * supplementaires (EmetteurNotification, ResolutionDestinataires),
     * injectes par le conteneur en production (dispatch reel) mais PAS lors
     * d'un appel direct de handle() comme ci-dessous : centralise pour ne
     * pas repeter les quatre arguments a chaque site d'appel.
     */
    private function executerJob(CalculerSuiviPeriode $job): void
    {
        $job->handle(
            app(ActivationModule::class),
            app(SuiviDePeriode::class),
            app(EmetteurNotification::class),
            app(ResolutionDestinataires::class),
        );
    }

    private function activerPilotage(Filiale $filiale): void
    {
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'pilotage', 'actif' => true]);
    }

    private function creerJeuActif(Filiale $filiale): JeuHypotheses
    {
        $jeu = JeuHypotheses::factory()->create([
            'filiale_id' => $filiale->getKey(),
            'date_debut' => '2026-01-01',
            'date_fin' => '2026-06-30',
        ]);

        $ligneOffre = LigneOffre::query()->create(['filiale_id' => $filiale->getKey(), 'libelle' => 'Etudes']);
        HypotheseLigne::query()->create([
            'filiale_id' => $filiale->getKey(),
            'jeu_id' => $jeu->getKey(),
            'ligne_offre_id' => $ligneOffre->getKey(),
            'part' => '1.0000',
            'ticket_moyen' => 10_000_000,
        ]);

        $valideur = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $jeu->update(['statut' => 'actif', 'valide_par' => $valideur->getKey(), 'valide_at' => Carbon::now()]);

        return $jeu->refresh();
    }

    public function test_sort_silencieusement_si_le_module_pilotage_est_inactif(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'pilotage', 'actif' => false]);
        $jeu = $this->creerJeuActif($filiale);

        $this->executerJob(new CalculerSuiviPeriode($filiale->getKey(), $jeu->getKey()));

        $this->assertSame(0, SuiviPeriode::query()->where('jeu_id', $jeu->getKey())->count());
    }

    public function test_sort_silencieusement_si_le_jeu_nest_pas_actif(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $this->activerPilotage($filiale);
        $jeu = JeuHypotheses::factory()->create(['filiale_id' => $filiale->getKey()]);

        $this->executerJob(new CalculerSuiviPeriode($filiale->getKey(), $jeu->getKey()));

        $this->assertSame(0, SuiviPeriode::query()->where('jeu_id', $jeu->getKey())->count());
    }

    public function test_calcule_et_journalise_les_transitions_pour_un_jeu_actif(): void
    {
        Log::shouldReceive('info')
            ->atLeast()->once()
            ->withArgs(fn (string $message): bool => $message === 'pilotage.suivi_periode.transition');

        Log::shouldReceive('info')
            ->once()
            ->withArgs(fn (string $message): bool => $message === 'pilotage.suivi_periode.calcule');

        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $this->activerPilotage($filiale);
        $jeu = $this->creerJeuActif($filiale);

        $this->executerJob(new CalculerSuiviPeriode($filiale->getKey(), $jeu->getKey()));

        $this->assertGreaterThan(0, SuiviPeriode::query()->where('jeu_id', $jeu->getKey())->count());
    }

    /**
     * BUG-L4-14, transpose a la console — BLOQUANT : le job lance sur la
     * filiale A n'ecrit AUCUNE ligne portant le filiale_id de B, et ses
     * chiffres n'incluent AUCUNE piste, AUCUN devis de B.
     */
    public function test_le_calcul_dune_filiale_najoute_aucune_ligne_pour_une_autre_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        $this->activerPilotage($filialeA);
        $this->activerPilotage($filialeB);

        $jeuA = $this->creerJeuActif($filialeA);
        $jeuB = $this->creerJeuActif($filialeB);

        $tiersB = Tiers::factory()->create(['filiale_id' => $filialeB->getKey()]);
        $commercialB = Utilisateur::factory()->create(['filiale_id' => $filialeB->getKey()]);
        $pisteB = Piste::factory()->create([
            'filiale_id' => $filialeB->getKey(),
            'tiers_id' => $tiersB->getKey(),
            'porteur_id' => $commercialB->getKey(),
            'statut' => 'gagnee',
        ]);
        Devis::factory()->create([
            'filiale_id' => $filialeB->getKey(),
            'piste_id' => $pisteB->getKey(),
            'statut' => 'accepte',
            'date_emission' => '2026-03-01',
            'date_acceptation' => '2026-03-05',
            'total_ht' => 555_000_000,
            'total_recurrent_mensuel_ht' => 0,
        ]);

        $this->executerJob(new CalculerSuiviPeriode($filialeA->getKey(), $jeuA->getKey()));

        $ligneA = SuiviPeriode::query()->where('jeu_id', $jeuA->getKey())->where('mois', '2026-03-01')->first();
        $this->assertSame(0, $ligneA->ca_signe);
        $this->assertSame(0, SuiviPeriode::query()->where('jeu_id', $jeuB->getKey())->count());
    }
}
