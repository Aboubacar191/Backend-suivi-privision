<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\Repli\ParametresFilialeParDefaut;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\EtapeBareme;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Services\ValeurPiste;
use Tests\TestCase;

/**
 * RG-P11, RG-P13 — docs/calculs.md § 2, ADR-L0-05. AUCUNE SOUSTRACTION :
 * valeur = total_ht (lignes ponctuelles) + recurrent_mensuel_ht x
 * duree_comptabilisation. L'ancienne formule soustrayait un
 * « mois_deja_comptes » defini nulle part — corrige le 14/09/2026.
 */
class ValeurPisteTest extends TestCase
{
    use RefreshDatabase;

    private ValeurPiste $service;

    private Filiale $filiale;

    private Tiers $tiers;

    private Utilisateur $utilisateur;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new ValeurPiste(new ParametresFilialeParDefaut);

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->id]);
        $this->tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->id]);
    }

    public function test_avant_toute_offre_rend_le_montant_estime_de_lentree_au_pipeline(): void
    {
        $piste = $this->creerPiste();
        $this->creerEntree($piste, 4_200_000);

        $this->assertSame(4_200_000, $this->service->pourPiste($piste->id));
    }

    public function test_sans_devis_ni_entree_rend_zero(): void
    {
        $piste = $this->creerPiste();

        $this->assertSame(0, $this->service->pourPiste($piste->id));
    }

    public function test_devis_brouillon_est_ignore_seul_le_montant_estime_compte(): void
    {
        $piste = $this->creerPiste();
        $this->creerEntree($piste, 4_200_000);
        $this->creerDevis($piste, statut: 'brouillon', version: 1, totalHt: 9_999_999);

        $this->assertSame(4_200_000, $this->service->pourPiste($piste->id));
    }

    public function test_devis_emis_rend_le_total_ht_ponctuel_seul_quand_aucun_recurrent(): void
    {
        $piste = $this->creerPiste();
        $this->creerDevis($piste, statut: 'emis', version: 1, totalHt: 2_500_000);

        $this->assertSame(2_500_000, $this->service->pourPiste($piste->id));
    }

    public function test_devis_emis_additionne_le_recurrent_multiplie_par_la_duree_par_defaut_de_douze_mois(): void
    {
        $piste = $this->creerPiste();
        $this->creerDevis($piste, statut: 'emis', version: 1, totalHt: 1_000_000, totalRecurrentMensuelHt: 50_000);

        // 1 000 000 + (50 000 x 12) = 1 600 000 — AUCUNE SOUSTRACTION.
        $this->assertSame(1_600_000, $this->service->pourPiste($piste->id));
    }

    public function test_devis_accepte_est_egalement_un_devis_actif(): void
    {
        $piste = $this->creerPiste();
        $this->creerDevis($piste, statut: 'accepte', version: 1, totalHt: 3_000_000);

        $this->assertSame(3_000_000, $this->service->pourPiste($piste->id));
    }

    public function test_bascule_sur_la_version_la_plus_haute_du_devis_emis(): void
    {
        $piste = $this->creerPiste();
        $this->creerDevis($piste, statut: 'emis', version: 1, totalHt: 1_000_000);
        $this->creerDevis($piste, statut: 'emis', version: 2, totalHt: 1_800_000);

        $this->assertSame(1_800_000, $this->service->pourPiste($piste->id));
    }

    public function test_la_forme_groupee_pourpistes_rend_le_meme_resultat_que_pourpiste(): void
    {
        $pisteAvecEntree = $this->creerPiste();
        $this->creerEntree($pisteAvecEntree, 500_000);

        $pisteAvecDevis = $this->creerPiste();
        $this->creerDevis($pisteAvecDevis, statut: 'emis', version: 1, totalHt: 2_000_000, totalRecurrentMensuelHt: 10_000);

        $resultat = $this->service->pourPistes([$pisteAvecEntree->id, $pisteAvecDevis->id]);

        $this->assertSame([
            $pisteAvecEntree->id => 500_000,
            $pisteAvecDevis->id => 2_120_000,
        ], $resultat);
    }

    public function test_la_forme_groupee_rend_un_tableau_vide_sur_une_liste_vide(): void
    {
        $this->assertSame([], $this->service->pourPistes([]));
    }

    private function creerPiste(): Piste
    {
        return Piste::factory()->create([
            'filiale_id' => $this->filiale->id,
            'tiers_id' => $this->tiers->id,
            'budget_alloue' => 999_999_999,
        ]);
    }

    private function creerEntree(Piste $piste, int $montantEstime): EntreePipeline
    {
        $ligneOffre = LigneOffre::create([
            'filiale_id' => $this->filiale->id,
            'libelle' => 'Etudes '.$piste->id,
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);

        $bareme = BaremeEntree::create([
            'filiale_id' => $this->filiale->id,
            'auteur_id' => $this->utilisateur->id,
            'version' => 1,
            'date_effet' => '2026-01-01',
            'statut' => 'actif',
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);

        $etape = EtapeBareme::create([
            'filiale_id' => $this->filiale->id,
            'bareme_id' => $bareme->id,
            'rang' => 1,
            'libelle' => 'Qualification',
            'proba_avec_concurrence' => '0.0500',
            'proba_sans_concurrence' => '0.0500',
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);

        return EntreePipeline::create([
            'filiale_id' => $this->filiale->id,
            'piste_id' => $piste->id,
            'ligne_offre_id' => $ligneOffre->id,
            'date_entree' => '2026-01-15',
            'bareme_id' => $bareme->id,
            'etape_bareme_id' => $etape->id,
            'concurrence_a_entree' => 'non',
            'probabilite_base' => '0.0500',
            'plafond' => '0.9000',
            'auteur_id' => $this->utilisateur->id,
            'montant_estime' => $montantEstime,
            'created_by' => $this->utilisateur->id,
            'updated_by' => $this->utilisateur->id,
        ]);
    }

    private function creerDevis(Piste $piste, string $statut, int $version, int $totalHt, int $totalRecurrentMensuelHt = 0): Devis
    {
        return Devis::factory()->create([
            'filiale_id' => $this->filiale->id,
            'piste_id' => $piste->id,
            'statut' => $statut,
            'version' => $version,
            'date_emission' => $statut === 'brouillon' ? null : '2026-02-01',
            'total_ht' => $totalHt,
            'total_tva' => 0,
            'total_ttc' => $totalHt,
            'total_recurrent_mensuel_ht' => $totalRecurrentMensuelHt,
        ]);
    }
}
