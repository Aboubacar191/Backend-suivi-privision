<?php

namespace Tests\Feature\Pilotage\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\EtapeBareme;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Services\ModifierEntreePipeline;
use Tests\TestCase;

/**
 * RG-P02, EF-P5.3, ADR-L5-02 — UNIQUES colonnes librement modifiables du
 * gel par colonne : ligne_offre_id et montant_estime.
 */
class ModifierEntreePipelineTest extends TestCase
{
    use RefreshDatabase;

    private ModifierEntreePipeline $service;

    private Filiale $filiale;

    private Utilisateur $auteur;

    private Piste $piste;

    private EntreePipeline $entree;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new ModifierEntreePipeline;

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $this->auteur->getKey(),
            'statut' => 'en_cours',
        ]);

        $ligneOffre = LigneOffre::query()->create(['filiale_id' => $this->filiale->getKey(), 'libelle' => 'Etudes']);
        $bareme = BaremeEntree::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'auteur_id' => $this->auteur->getKey(),
            'version' => 1,
            'statut' => 'actif',
            'date_effet' => '2026-01-01',
        ]);
        $etape = EtapeBareme::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'bareme_id' => $bareme->getKey(),
            'rang' => 1,
            'libelle' => 'Qualification',
            'proba_avec_concurrence' => '0.0500',
            'proba_sans_concurrence' => '0.0500',
        ]);

        $this->entree = EntreePipeline::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'ligne_offre_id' => $ligneOffre->getKey(),
            'date_entree' => '2026-09-18',
            'bareme_id' => $bareme->getKey(),
            'etape_bareme_id' => $etape->getKey(),
            'concurrence_a_entree' => 'non',
            'probabilite_base' => '0.0500',
            'plafond' => '0.9000',
            'auteur_id' => $this->auteur->getKey(),
            'montant_estime' => 1_000_000,
        ]);
    }

    public function test_modifie_le_montant_estime_tant_quaucune_offre_nest_emise(): void
    {
        $modifiee = $this->service->modifier($this->entree, $this->auteur, null, 5_000_000);

        $this->assertSame(5_000_000, $modifiee->montant_estime);
    }

    public function test_modifie_la_ligne_doffre_tant_que_la_piste_nest_pas_close(): void
    {
        $nouvelleLigne = LigneOffre::query()->create(['filiale_id' => $this->filiale->getKey(), 'libelle' => 'Conseil']);

        $modifiee = $this->service->modifier($this->entree, $this->auteur, $nouvelleLigne->getKey(), null);

        $this->assertSame($nouvelleLigne->getKey(), $modifiee->ligne_offre_id);
    }

    public function test_refuse_le_changement_de_ligne_doffre_sur_une_piste_close(): void
    {
        $this->piste->statut = 'gagnee';
        $this->piste->save();

        $nouvelleLigne = LigneOffre::query()->create(['filiale_id' => $this->filiale->getKey(), 'libelle' => 'Conseil']);

        $this->expectException(ConflitDonnees::class);

        try {
            $this->service->modifier($this->entree, $this->auteur, $nouvelleLigne->getKey(), null);
        } catch (ConflitDonnees $exception) {
            $this->assertSame('piste_close', $exception->codeMetier);

            throw $exception;
        }
    }

    public function test_refuse_une_ligne_doffre_inactive(): void
    {
        $ligneInactive = LigneOffre::query()->create(['filiale_id' => $this->filiale->getKey(), 'libelle' => 'Facilitation', 'actif' => false]);

        $this->expectException(DonneeInvalideMetier::class);

        try {
            $this->service->modifier($this->entree, $this->auteur, $ligneInactive->getKey(), null);
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('ligne_offre_inactive', $exception->codeMetier);

            throw $exception;
        }
    }

    public function test_refuse_le_montant_estime_des_quune_offre_est_emise(): void
    {
        Devis::factory()->emis()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $this->piste->getKey()]);

        $this->expectException(ConflitDonnees::class);

        try {
            $this->service->modifier($this->entree, $this->auteur, null, 9_000_000);
        } catch (ConflitDonnees $exception) {
            $this->assertSame('offre_deja_emise', $exception->codeMetier);

            throw $exception;
        }
    }
}
