<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\CascadeCalculee;
use Modules\Pilotage\Models\HypotheseLigne;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Services\CalculCascade;
use Modules\Pilotage\Services\EnregistrementCascade;
use Tests\TestCase;

/**
 * ADR-L6-04, seuils_qualite.ecrivains_de_cascade_calculee = 1 — SEUL
 * ECRIVAIN de pilotage_cascade_calculee. CalculCascade N'ECRIT RIEN.
 */
class EnregistrementCascadeTest extends TestCase
{
    use RefreshDatabase;

    private EnregistrementCascade $service;

    private Filiale $filiale;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new EnregistrementCascade(new CalculCascade);

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
    }

    /**
     * Les lignes filles sont TOUJOURS creees pendant que le jeu est encore
     * 'brouillon' (le trigger trg_hypothese_ligne_gel, famille 2 d'ADR-L6-05,
     * refuse tout INSERT des que le parent ne l'est plus). La transition
     * vers un statut non brouillon se fait ENSUITE, en une seule mise a
     * jour directe (statut, valide_par, valide_at) — la seule que le
     * trigger trg_jeu_hypotheses_gel (famille 1) autorise depuis
     * 'brouillon'.
     */
    private function creerJeuAvecLignes(string $statut = 'brouillon'): JeuHypotheses
    {
        $jeu = JeuHypotheses::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'date_debut' => '2026-01-01',
            'date_fin' => '2026-12-31',
            'objectif_ca' => 400_000_000,
            'taux_closing' => '0.2500',
            'taux_piste_offre' => '0.5000',
            'rdv_moyens_par_offre' => '3.0',
        ]);

        $ligneOffreA = LigneOffre::query()->create(['filiale_id' => $this->filiale->getKey(), 'libelle' => 'Etudes']);
        $ligneOffreB = LigneOffre::query()->create(['filiale_id' => $this->filiale->getKey(), 'libelle' => 'Conseil']);

        HypotheseLigne::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'jeu_id' => $jeu->getKey(),
            'ligne_offre_id' => $ligneOffreA->getKey(),
            'part' => '0.6000',
            'ticket_moyen' => 25_000_000,
        ]);
        HypotheseLigne::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'jeu_id' => $jeu->getKey(),
            'ligne_offre_id' => $ligneOffreB->getKey(),
            'part' => '0.4000',
            'ticket_moyen' => 15_000_000,
        ]);

        if (in_array($statut, ['actif', 'archive'], true)) {
            $valideur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
            $jeu->update(['statut' => $statut, 'valide_par' => $valideur->getKey(), 'valide_at' => now()]);
        } elseif ($statut !== 'brouillon') {
            $jeu->update(['statut' => $statut]);
        }

        return $jeu->refresh();
    }

    public function test_enregistre_une_ligne_par_hypothese_plus_une_ligne_de_total(): void
    {
        $jeu = $this->creerJeuAvecLignes();

        $this->service->enregistrer($jeu);

        $this->assertSame(3, CascadeCalculee::query()->where('jeu_id', $jeu->getKey())->count());
        $this->assertSame(1, CascadeCalculee::query()->where('jeu_id', $jeu->getKey())->whereNull('ligne_offre_id')->count());
    }

    public function test_le_total_persiste_est_la_somme_des_lignes(): void
    {
        $jeu = $this->creerJeuAvecLignes();

        $resultat = $this->service->enregistrer($jeu);

        $total = CascadeCalculee::query()->where('jeu_id', $jeu->getKey())->whereNull('ligne_offre_id')->first();

        $this->assertSame($resultat['total']['affaires'], $total->affaires);
        $this->assertSame($resultat['total']['offres'], $total->offres);
        $this->assertSame($resultat['total']['pipeline_requis'], $total->pipeline_requis);
    }

    public function test_un_second_enregistrement_remplace_le_premier_sans_doublon(): void
    {
        $jeu = $this->creerJeuAvecLignes();

        $this->service->enregistrer($jeu);
        $this->service->enregistrer($jeu);

        $this->assertSame(3, CascadeCalculee::query()->where('jeu_id', $jeu->getKey())->count());
    }

    public function test_refuse_denregistrer_sur_un_jeu_actif(): void
    {
        $jeu = $this->creerJeuAvecLignes('actif');

        $this->expectException(ConflitDonnees::class);

        try {
            $this->service->enregistrer($jeu);
        } catch (ConflitDonnees $exception) {
            $this->assertSame('cascade_figee', $exception->codeMetier);

            throw $exception;
        }
    }

    public function test_refuse_denregistrer_sur_un_jeu_archive(): void
    {
        $jeu = $this->creerJeuAvecLignes('archive');

        $this->expectException(ConflitDonnees::class);

        $this->service->enregistrer($jeu);
    }

    public function test_accepte_denregistrer_sur_un_jeu_en_validation(): void
    {
        $jeu = $this->creerJeuAvecLignes('en_validation');

        $this->service->enregistrer($jeu);

        $this->assertSame(3, CascadeCalculee::query()->where('jeu_id', $jeu->getKey())->count());
    }
}
