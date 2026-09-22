<?php

namespace Tests\Feature\Pilotage\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\GrilleScoring;
use Modules\Pilotage\Services\VersionGrille;
use Tests\TestCase;

/**
 * EF-P4.3, ADR-L5-03 point (5) — creer une version n+1 COPIE la grille
 * active dans un nouveau brouillon. score_min N'EST PAS COPIE : il sera
 * RECALCULE a l'activation (ADR-L5-04).
 */
class VersionGrilleTest extends TestCase
{
    use RefreshDatabase;

    private VersionGrille $service;

    private Filiale $filiale;

    private Utilisateur $auteur;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new VersionGrille;

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    public function test_copierdepuisactive_duplique_criteres_et_options_avec_version_incrementee_et_score_min_remis_a_zero(): void
    {
        $active = GrilleScoring::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'auteur_id' => $this->auteur->getKey(),
            'version' => 1,
            'score_min' => 10,
            'statut' => 'actif',
            'date_effet' => '2026-01-01',
        ]);
        $critere = $active->criteres()->create(['filiale_id' => $this->filiale->getKey(), 'libelle' => 'Budget', 'ordre' => 1]);
        $critere->options()->create(['filiale_id' => $this->filiale->getKey(), 'libelle' => 'Faible', 'points' => 0, 'ordre' => 1]);
        $critere->options()->create(['filiale_id' => $this->filiale->getKey(), 'libelle' => 'Eleve', 'points' => 100, 'ordre' => 2]);

        $copie = $this->service->copierDepuisActive($this->filiale->getKey(), $this->auteur);

        $this->assertSame(2, $copie->version);
        $this->assertSame('brouillon', $copie->statut);
        $this->assertSame(0, $copie->score_min, 'score_min N\'EST PAS copie : il sera recalcule a l\'activation (ADR-L5-04).');
        $this->assertCount(1, $copie->criteres);
        $this->assertCount(2, $copie->criteres->first()->options);
        $this->assertNotSame($critere->getKey(), $copie->criteres->first()->getKey());
    }

    public function test_copierdepuisactive_refuse_sans_grille_active(): void
    {
        $this->expectException(ConflitDonnees::class);

        try {
            $this->service->copierDepuisActive($this->filiale->getKey(), $this->auteur);
        } catch (ConflitDonnees $exception) {
            $this->assertSame('aucune_grille_active', $exception->codeMetier);

            throw $exception;
        }
    }
}
