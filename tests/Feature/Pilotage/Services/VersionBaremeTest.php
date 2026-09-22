<?php

namespace Tests\Feature\Pilotage\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Services\VersionBareme;
use Tests\TestCase;

/**
 * EF-P3.3, ADR-L5-03 point (5) — creer une version n+1 COPIE le contenu de
 * la version active dans un nouveau brouillon.
 */
class VersionBaremeTest extends TestCase
{
    use RefreshDatabase;

    private VersionBareme $service;

    private Filiale $filiale;

    private Utilisateur $auteur;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new VersionBareme;

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    public function test_creerbrouillon_pose_la_version_successeur_du_maximum_de_la_filiale(): void
    {
        BaremeEntree::query()->create(['filiale_id' => $this->filiale->getKey(), 'auteur_id' => $this->auteur->getKey(), 'version' => 3, 'statut' => 'archive', 'date_effet' => '2026-01-01']);

        $bareme = $this->service->creerBrouillon($this->filiale->getKey(), $this->auteur, [
            ['rang' => 1, 'libelle' => 'Qualification', 'proba_avec_concurrence' => '0.0500', 'proba_sans_concurrence' => '0.0500'],
        ]);

        $this->assertSame(4, $bareme->version);
        $this->assertSame('brouillon', $bareme->statut);
    }

    /**
     * ADR-L5-03 point (5) — le contenu copie est IDENTIQUE, la version est
     * incrementee, et AUCUNE ligne n'est partagee avec la version source
     * (duplication assumee).
     */
    public function test_copierdepuisactif_duplique_les_etapes_sans_rien_partager(): void
    {
        $actif = BaremeEntree::query()->create(['filiale_id' => $this->filiale->getKey(), 'auteur_id' => $this->auteur->getKey(), 'version' => 1, 'statut' => 'actif', 'date_effet' => '2026-01-01']);
        $actif->etapes()->create(['filiale_id' => $this->filiale->getKey(), 'rang' => 1, 'libelle' => 'Qualification', 'proba_avec_concurrence' => '0.0500', 'proba_sans_concurrence' => '0.0500']);
        $actif->etapes()->create(['filiale_id' => $this->filiale->getKey(), 'rang' => 2, 'libelle' => 'Negociation', 'proba_avec_concurrence' => '0.7000', 'proba_sans_concurrence' => '0.9000']);

        $copie = $this->service->copierDepuisActif($this->filiale->getKey(), $this->auteur);

        $this->assertSame(2, $copie->version);
        $this->assertSame('brouillon', $copie->statut);
        $this->assertCount(2, $copie->etapes);
        $this->assertNotEquals($actif->etapes->pluck('id')->sort()->values()->all(), $copie->etapes->pluck('id')->sort()->values()->all());
        $this->assertSame(['Qualification', 'Negociation'], $copie->etapes->sortBy('rang')->pluck('libelle')->values()->all());
    }

    public function test_copierdepuisactif_refuse_sans_bareme_actif(): void
    {
        $this->expectException(ConflitDonnees::class);

        try {
            $this->service->copierDepuisActif($this->filiale->getKey(), $this->auteur);
        } catch (ConflitDonnees $exception) {
            $this->assertSame('aucun_bareme_actif', $exception->codeMetier);

            throw $exception;
        }
    }
}
