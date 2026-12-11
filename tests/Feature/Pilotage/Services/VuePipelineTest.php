<?php

namespace Tests\Feature\Pilotage\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\EtapeBareme;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Services\CalculProbabilite;
use Modules\Pilotage\Services\ValeurPiste;
use Modules\Pilotage\Services\VuePipeline;
use Tests\TestCase;

/**
 * EF-P5.4, EF-P5.5, ADR-L5-08 — compose la vue pipeline en un nombre
 * CONSTANT de requetes (formes groupees anti N+1).
 */
class VuePipelineTest extends TestCase
{
    use RefreshDatabase;

    private VuePipeline $service;

    private Filiale $filiale;

    private Utilisateur $auteur;

    private LigneOffre $ligneOffre;

    private BaremeEntree $bareme;

    private EtapeBareme $etape;

    protected function setUp(): void
    {
        parent::setUp();

        $resolveur = new class implements ResolveurParametreFiliale
        {
            public function delaiModificationActiviteHeures(int $filialeId): int
            {
                return 24;
            }

            public function validationConversionActive(int $filialeId): bool
            {
                return false;
            }

            public function delaiCompteNonTravailleJours(int $filialeId): int
            {
                return 30;
            }

            public function dureeComptabilisationMois(int $filialeId): int
            {
                return 12;
            }

            public function seuilEcartHypothesePct(int $filialeId): string
            {
                return '10';
            }

            public function seuilEcartAlertePct(int $filialeId): string
            {
                return '10';
            }

            public function delaiScorePerimeJours(int $filialeId): int
            {
                return 30;
            }

            public function delaiPisteDormanteJours(int $filialeId): int
            {
                return 30;
            }

            public function delaiRelanceAvantEcheanceJours(int $filialeId): int
            {
                return 3;
            }

            public function delaiClientAncienMois(int $filialeId): int
            {
                return 24;
            }

            public function lignesLibresAutorisees(int $filialeId): bool
            {
                return true;
            }

            public function seuilValidationDevisNiveau1(int $filialeId): ?int
            {
                return null;
            }

            public function seuilValidationDevisNiveau2(int $filialeId): ?int
            {
                return null;
            }
        };

        $this->service = new VuePipeline(new CalculProbabilite, new ValeurPiste($resolveur));

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $this->ligneOffre = LigneOffre::query()->create(['filiale_id' => $this->filiale->getKey(), 'libelle' => 'Etudes']);
        $this->bareme = BaremeEntree::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'auteur_id' => $this->auteur->getKey(),
            'version' => 1,
            'statut' => 'actif',
            'date_effet' => '2026-01-01',
        ]);
        $this->etape = EtapeBareme::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'bareme_id' => $this->bareme->getKey(),
            'rang' => 1,
            'libelle' => 'Qualification',
            'proba_avec_concurrence' => '0.2000',
            'proba_sans_concurrence' => '0.2000',
        ]);
    }

    private function creerPisteAvecEntree(int $montant): Piste
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $this->auteur->getKey(),
            'statut' => 'en_cours',
        ]);

        EntreePipeline::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'ligne_offre_id' => $this->ligneOffre->getKey(),
            'date_entree' => '2026-09-18',
            'bareme_id' => $this->bareme->getKey(),
            'etape_bareme_id' => $this->etape->getKey(),
            'concurrence_a_entree' => 'non',
            'probabilite_base' => '0.2000',
            'plafond' => '0.9000',
            'auteur_id' => $this->auteur->getKey(),
            'montant_estime' => $montant,
        ]);

        return $piste;
    }

    public function test_composer_calcule_les_totaux_du_pipeline(): void
    {
        $this->creerPisteAvecEntree(1_000_000);
        $this->creerPisteAvecEntree(2_000_000);

        $pistes = Piste::query()->get();
        $resultat = $this->service->composer($pistes);

        $this->assertCount(2, $resultat['lignes']);
        $this->assertSame(3_000_000, $resultat['totaux']['pipeline_brut']);
        // ca_pondere de chaque ligne = valeur x 0,2000 (aucune evaluation).
        $this->assertSame(600_000, $resultat['totaux']['pipeline_pondere']);
    }

    /**
     * ADR-L5-08 — le nombre de requetes est CONSTANT quel que soit N : la
     * preuve n'est PAS un plafond, c'est l'EGALITE des deux mesures (N=1
     * puis N=5).
     */
    public function test_le_nombre_de_requetes_est_constant_quel_que_soit_le_nombre_de_pistes(): void
    {
        $this->creerPisteAvecEntree(1_000_000);
        $unePiste = Piste::query()->get();

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->service->composer($unePiste);
        $requetesPourUne = count(DB::getQueryLog());

        for ($i = 0; $i < 4; $i++) {
            $this->creerPisteAvecEntree(1_000_000);
        }
        $cinqPistes = Piste::query()->get();

        DB::flushQueryLog();
        $this->service->composer($cinqPistes);
        $requetesPourCinq = count(DB::getQueryLog());

        $this->assertSame($requetesPourUne, $requetesPourCinq, 'Le nombre de requetes doit etre IDENTIQUE : preuve de l\'absence de N+1.');
        $this->assertGreaterThan(0, $requetesPourUne, 'Aucune requete mesuree : le test ne verifie rien.');
    }
}
