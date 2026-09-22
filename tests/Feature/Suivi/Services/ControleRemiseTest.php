<?php

namespace Tests\Feature\Suivi\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ParametreFiliale as ParametreFilialeModele;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Services\ControleRemise;
use Modules\Suivi\Services\ParametreFiliale;
use Tests\TestCase;

/**
 * ARCHI-L4 § ADR-L4-04 — RG-31 : quatre declencheurs, deux seuils, taux
 * autorise (minimum non nul auteur/article). couverture_services_de_calcul
 * = 100 % (ARCHI-L4 seuils_qualite) : chaque branche est exercee ici.
 */
class ControleRemiseTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Utilisateur $auteur;

    private Devis $devis;

    private ControleRemise $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->filiale = Filiale::factory()->for(Groupe::factory())->create();
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'taux_remise_max' => '15.00']);

        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $this->auteur->getKey(),
        ]);
        $this->devis = Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'created_by' => $this->auteur->getKey(),
        ]);

        $this->creerSeuils(5_000_000, 20_000_000);

        $this->service = new ControleRemise(new ParametreFiliale);
    }

    public function test_aucun_declencheur_ne_rend_aucun_motif_ni_aucun_niveau(): void
    {
        $lignes = [$this->ligne(remisePct: '10.00', prixUnitaireHt: 100_000, prixPlancher: 50_000, articleId: 1, remiseMax: null)];

        $resultat = $this->service->evaluer($this->devis, $this->auteur, $lignes, totalHt: 100_000);

        $this->assertSame([], $resultat['motifs']);
        $this->assertSame([], $resultat['niveaux']);
    }

    public function test_remise_superieure_au_taux_autorise_de_lauteur_declenche_le_niveau_1(): void
    {
        // Auteur limite a 15,00 %, ligne a 20,00 % de remise.
        $lignes = [$this->ligne(remisePct: '20.00', prixUnitaireHt: 100_000, prixPlancher: null, articleId: 1, remiseMax: null)];

        $resultat = $this->service->evaluer($this->devis, $this->auteur, $lignes, totalHt: 80_000);

        $this->assertSame(['remise_superieure_au_taux_autorise'], $resultat['motifs']);
        $this->assertSame([1], $resultat['niveaux']);
    }

    public function test_taux_remise_max_null_de_lauteur_vaut_zero_jamais_illimite(): void
    {
        $auteurSansLimite = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'taux_remise_max' => null]);

        // La moindre remise > 0 declenche, puisque NULL vaut ZERO (ADR-L4-04).
        $lignes = [$this->ligne(remisePct: '0.01', prixUnitaireHt: 100_000, prixPlancher: null, articleId: 1, remiseMax: null)];

        $resultat = $this->service->evaluer($this->devis, $auteurSansLimite, $lignes, totalHt: 100_000);

        $this->assertSame(['remise_superieure_au_taux_autorise'], $resultat['motifs']);
    }

    public function test_remise_max_de_larticle_reduit_le_taux_autorise_au_minimum(): void
    {
        // Auteur autorise a 15,00 %, article limite a 5,00 % : le minimum (5 %) fait foi.
        $lignes = [$this->ligne(remisePct: '10.00', prixUnitaireHt: 100_000, prixPlancher: null, articleId: 1, remiseMax: '5.00')];

        $resultat = $this->service->evaluer($this->devis, $this->auteur, $lignes, totalHt: 90_000);

        $this->assertSame(['remise_superieure_au_taux_autorise'], $resultat['motifs']);
    }

    public function test_prix_sous_le_plancher_declenche_le_niveau_1(): void
    {
        $lignes = [$this->ligne(remisePct: '0.00', prixUnitaireHt: 40_000, prixPlancher: 50_000, articleId: 1, remiseMax: null)];

        $resultat = $this->service->evaluer($this->devis, $this->auteur, $lignes, totalHt: 40_000);

        $this->assertSame(['prix_sous_le_plancher'], $resultat['motifs']);
        $this->assertSame([1], $resultat['niveaux']);
    }

    public function test_ligne_hors_catalogue_declenche_le_niveau_1(): void
    {
        $lignes = [$this->ligne(remisePct: '0.00', prixUnitaireHt: 100_000, prixPlancher: null, articleId: null, remiseMax: null)];

        $resultat = $this->service->evaluer($this->devis, $this->auteur, $lignes, totalHt: 100_000);

        $this->assertSame(['ligne_hors_catalogue'], $resultat['motifs']);
        $this->assertSame([1], $resultat['niveaux']);
    }

    public function test_total_superieur_au_seuil_1_declenche_le_niveau_1_seul(): void
    {
        $lignes = [$this->ligne(remisePct: '0.00', prixUnitaireHt: 6_000_000, prixPlancher: null, articleId: 1, remiseMax: null)];

        $resultat = $this->service->evaluer($this->devis, $this->auteur, $lignes, totalHt: 6_000_000);

        $this->assertSame(['total_superieur_au_seuil_1'], $resultat['motifs']);
        $this->assertSame([1], $resultat['niveaux']);
    }

    public function test_total_superieur_au_seuil_2_declenche_les_deux_niveaux(): void
    {
        $lignes = [$this->ligne(remisePct: '0.00', prixUnitaireHt: 21_000_000, prixPlancher: null, articleId: 1, remiseMax: null)];

        $resultat = $this->service->evaluer($this->devis, $this->auteur, $lignes, totalHt: 21_000_000);

        $this->assertSame(['total_superieur_au_seuil_1', 'total_superieur_au_seuil_2'], $resultat['motifs']);
        $this->assertSame([1, 2], $resultat['niveaux']);
    }

    public function test_seuil_absent_leve_avant_toute_decision_le_devis_reste_hors_de_portee(): void
    {
        $autreFiliale = Filiale::factory()->for(Groupe::factory())->create();
        $autreAuteur = Utilisateur::factory()->create(['filiale_id' => $autreFiliale->getKey()]);
        $tiers = Tiers::factory()->create(['filiale_id' => $autreFiliale->getKey()]);
        $piste = Piste::factory()->create(['filiale_id' => $autreFiliale->getKey(), 'tiers_id' => $tiers->getKey(), 'porteur_id' => $autreAuteur->getKey()]);
        $devisSansSeuils = Devis::factory()->create([
            'filiale_id' => $autreFiliale->getKey(),
            'piste_id' => $piste->getKey(),
            'created_by' => $autreAuteur->getKey(),
        ]);

        $this->expectException(ConflitDonnees::class);

        try {
            $this->service->evaluer($devisSansSeuils, $autreAuteur, [], totalHt: 0);
        } catch (ConflitDonnees $exception) {
            $this->assertSame('seuil_validation_devis_absent', $exception->codeMetier);

            throw $exception;
        }
    }

    /**
     * @return array{article_id: ?int, prix_unitaire_ht: int, remise_pct: string, prix_plancher: ?int, remise_max: ?string}
     */
    private function ligne(string $remisePct, int $prixUnitaireHt, ?int $prixPlancher, ?int $articleId, ?string $remiseMax): array
    {
        return [
            'article_id' => $articleId,
            'prix_unitaire_ht' => $prixUnitaireHt,
            'remise_pct' => $remisePct,
            'prix_plancher' => $prixPlancher,
            'remise_max' => $remiseMax,
        ];
    }

    private function creerSeuils(int $niveau1, int $niveau2): void
    {
        ParametreFilialeModele::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'seuil_validation_devis_niveau_1',
            'valeur' => (string) $niveau1,
            'type' => 'montant',
            'module' => 'suivi',
        ]);

        ParametreFilialeModele::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'seuil_validation_devis_niveau_2',
            'valeur' => (string) $niveau2,
            'type' => 'montant',
            'module' => 'suivi',
        ]);
    }
}
