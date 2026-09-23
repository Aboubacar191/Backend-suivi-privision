<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Pilotage\Models\HypotheseLigne;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Models\SuiviPeriode;
use Modules\Pilotage\Services\EnregistrementCascade;
use Modules\Pilotage\Services\ValeursObservees;
use Tests\TestCase;

/**
 * EF-P6.8, RG-P19 — TEST DE REJET DU LOT S'IL MANQUE
 * (conventions.strategie_tests.test_du_null_des_valeurs_observees) : une
 * periode SANS offre emise rend null, JAMAIS 0,0000 — l'inverse (offres
 * emises, aucune signature) rend '0.0000'. Les deux cas DOIVENT produire des
 * reponses DIFFERENTES.
 */
class ValeursObserveesTest extends TestCase
{
    use RefreshDatabase;

    private ValeursObservees $service;

    private Filiale $filiale;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(ValeursObservees::class);

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
    }

    private function creerJeu(): JeuHypotheses
    {
        $jeu = JeuHypotheses::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'taux_closing' => '0.2500',
            'taux_piste_offre' => '0.5000',
            'rdv_moyens_par_offre' => '3.0',
        ]);

        $ligneOffre = LigneOffre::query()->create(['filiale_id' => $this->filiale->getKey(), 'libelle' => 'Etudes '.$jeu->getKey()]);

        HypotheseLigne::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'jeu_id' => $jeu->getKey(),
            'ligne_offre_id' => $ligneOffre->getKey(),
            'part' => '1.0000',
            'ticket_moyen' => 10_000_000,
        ]);

        return $jeu;
    }

    /**
     * BUG-L6-07 — cree un jeu, ses lignes d'hypothese, et PERSISTE la
     * cascade via le seul ecrivain autorise (EnregistrementCascade) : c'est
     * Sigma(affaires) issu de CETTE persistance que ticketMoyenHypothese()
     * doit lire, jamais un recalcul a la main.
     *
     * @param  list<array{part: string, ticket_moyen: int}>  $lignes
     */
    private function creerJeuAvecCascade(int $objectifCa, string $tauxClosing, string $tauxPisteOffre, string $rdv, array $lignes): JeuHypotheses
    {
        $jeu = JeuHypotheses::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'objectif_ca' => $objectifCa,
            'taux_closing' => $tauxClosing,
            'taux_piste_offre' => $tauxPisteOffre,
            'rdv_moyens_par_offre' => $rdv,
        ]);

        foreach ($lignes as $index => $ligne) {
            $ligneOffre = LigneOffre::query()->create([
                'filiale_id' => $this->filiale->getKey(),
                'libelle' => 'Ligne '.$index.' '.$jeu->getKey(),
            ]);

            HypotheseLigne::query()->create([
                'filiale_id' => $this->filiale->getKey(),
                'jeu_id' => $jeu->getKey(),
                'ligne_offre_id' => $ligneOffre->getKey(),
                'part' => $ligne['part'],
                'ticket_moyen' => $ligne['ticket_moyen'],
            ]);
        }

        app(EnregistrementCascade::class)->enregistrer($jeu);

        return $jeu;
    }

    /**
     * @param  array<string, int>  $valeurs
     */
    private function creerSuiviPeriode(JeuHypotheses $jeu, array $valeurs): SuiviPeriode
    {
        return SuiviPeriode::query()->create(array_merge([
            'filiale_id' => $this->filiale->getKey(),
            'jeu_id' => $jeu->getKey(),
            'mois' => '2026-01-01',
            'ca_signe' => 0,
            'affaires' => 0,
            'offres_emises' => 0,
            'rdv_effectues' => 0,
            'pistes_qualifiees' => 0,
            'pipeline_brut' => 0,
            'pipeline_pondere' => 0,
            'statut' => 'securise',
            'calcule_at' => now(),
        ], $valeurs));
    }

    public function test_sans_aucune_offre_emise_le_taux_de_closing_observe_est_null(): void
    {
        $jeu = $this->creerJeu();
        $this->creerSuiviPeriode($jeu, ['affaires' => 0, 'offres_emises' => 0]);

        $resultat = $this->service->pourJeu($jeu);

        $this->assertNull($resultat['taux_closing']['observe']);
    }

    public function test_avec_des_offres_emises_et_aucune_signature_le_taux_de_closing_observe_est_zero(): void
    {
        $jeu = $this->creerJeu();
        $this->creerSuiviPeriode($jeu, ['affaires' => 0, 'offres_emises' => 10]);

        $resultat = $this->service->pourJeu($jeu);

        $this->assertSame('0.0000', $resultat['taux_closing']['observe']);
    }

    public function test_le_cas_sans_offre_et_le_cas_avec_offres_non_signees_produisent_des_reponses_differentes(): void
    {
        $jeuSansOffre = $this->creerJeu();
        $this->creerSuiviPeriode($jeuSansOffre, ['affaires' => 0, 'offres_emises' => 0]);

        $jeuAvecOffresNonSignees = $this->creerJeu();
        $this->creerSuiviPeriode($jeuAvecOffresNonSignees, ['affaires' => 0, 'offres_emises' => 10]);

        $resultatSansOffre = $this->service->pourJeu($jeuSansOffre);
        $resultatAvecOffres = $this->service->pourJeu($jeuAvecOffresNonSignees);

        $this->assertNotSame($resultatSansOffre['taux_closing']['observe'], $resultatAvecOffres['taux_closing']['observe']);
    }

    public function test_un_taux_de_closing_observe_egal_a_lhypothese_ne_franchit_pas_le_seuil(): void
    {
        $jeu = $this->creerJeu();
        // hypothese taux_closing = 0,2500. affaires/offres = 25/100 = 0,2500.
        $this->creerSuiviPeriode($jeu, ['affaires' => 25, 'offres_emises' => 100]);

        $resultat = $this->service->pourJeu($jeu);

        $this->assertSame('0.2500', $resultat['taux_closing']['observe']);
        $this->assertFalse($resultat['taux_closing']['seuil_franchi']);
    }

    public function test_un_ecart_important_franchit_le_seuil_par_defaut_de_dix_pour_cent(): void
    {
        $jeu = $this->creerJeu();
        // hypothese 0,2500, observe 0,5000 : ecart de 100 % >> seuil 10 %.
        $this->creerSuiviPeriode($jeu, ['affaires' => 50, 'offres_emises' => 100]);

        $resultat = $this->service->pourJeu($jeu);

        $this->assertTrue($resultat['taux_closing']['seuil_franchi']);
    }

    public function test_ne_modifie_jamais_lhypothese_saisie(): void
    {
        $jeu = $this->creerJeu();
        $this->creerSuiviPeriode($jeu, ['affaires' => 50, 'offres_emises' => 100]);

        $this->service->pourJeu($jeu);

        $jeu->refresh();
        $this->assertSame('0.2500', $jeu->taux_closing);
    }

    public function test_le_ticket_moyen_observe_est_null_sans_affaire_signee(): void
    {
        $jeu = $this->creerJeu();
        $this->creerSuiviPeriode($jeu, ['ca_signe' => 0, 'affaires' => 0]);

        $resultat = $this->service->pourJeu($jeu);

        $this->assertNull($resultat['ticket_moyen']['observe']);
    }

    public function test_le_ticket_moyen_observe_moyenne_le_ca_signe_par_le_nombre_daffaires(): void
    {
        $jeu = $this->creerJeu();
        $this->creerSuiviPeriode($jeu, ['ca_signe' => 20_000_000, 'affaires' => 2]);

        $resultat = $this->service->pourJeu($jeu);

        $this->assertSame(10_000_000, $resultat['ticket_moyen']['observe']);
    }

    /**
     * BUG-L6-07 — cas de reference docs/tests.md § 1 (objectif 400 000 000,
     * closing 0,25, rdv 3, piste->offre 0,50 ; parts 35/10/20/35, tickets
     * 25M/15M/10M/40M -> Sigma affaires = 6+3+8+4 = 21). Le ticket moyen
     * HYPOTHESE doit etre LA MEME STATISTIQUE que l'observe
     * (total/effectif) : objectif_ca / Sigma(affaires) = 19 047 619, et NON
     * la moyenne ponderee par part (26 250 000) que rendait l'ancien code.
     */
    public function test_le_ticket_moyen_hypothese_est_objectif_ca_sur_somme_des_affaires_de_la_cascade(): void
    {
        $jeu = $this->creerJeuAvecCascade(
            objectifCa: 400_000_000,
            tauxClosing: '0.2500',
            tauxPisteOffre: '0.5000',
            rdv: '3.0',
            lignes: [
                ['part' => '0.3500', 'ticket_moyen' => 25_000_000],
                ['part' => '0.1000', 'ticket_moyen' => 15_000_000],
                ['part' => '0.2000', 'ticket_moyen' => 10_000_000],
                ['part' => '0.3500', 'ticket_moyen' => 40_000_000],
            ],
        );

        $resultat = $this->service->pourJeu($jeu);

        $this->assertSame(19_047_619, $resultat['ticket_moyen']['hypothese']);
        $this->assertNotSame(26_250_000, $resultat['ticket_moyen']['hypothese']);
    }

    /**
     * BUG-L6-07 — DOCUMENTE POURQUOI LE DEFAUT ETAIT INVISIBLE : a tickets
     * HOMOGENES, la moyenne ponderee par part et le rapport
     * objectif_ca / Sigma(affaires) coincident (les deux valent le ticket
     * commun), donc l'ecart structurel ne se voit pas sur un jeu de donnees
     * a tickets egaux.
     */
    public function test_a_tickets_homogenes_le_ticket_moyen_hypothese_vaut_le_ticket_commun(): void
    {
        $jeu = $this->creerJeuAvecCascade(
            objectifCa: 40_000_000,
            tauxClosing: '0.2500',
            tauxPisteOffre: '0.5000',
            rdv: '3.0',
            lignes: [
                ['part' => '0.5000', 'ticket_moyen' => 10_000_000],
                ['part' => '0.5000', 'ticket_moyen' => 10_000_000],
            ],
        );

        $resultat = $this->service->pourJeu($jeu);

        $this->assertSame(10_000_000, $resultat['ticket_moyen']['hypothese']);
    }

    /**
     * BUG-L6-07 — REGLE DU NULL : tant que la cascade n'a pas ete calculee
     * pour le jeu (aucune ligne pilotage.cascade_calculee), Sigma(affaires)
     * n'est pas disponible : null, jamais 0.
     */
    public function test_le_ticket_moyen_hypothese_est_null_sans_cascade_calculee(): void
    {
        $jeu = $this->creerJeu();

        $resultat = $this->service->pourJeu($jeu);

        $this->assertNull($resultat['ticket_moyen']['hypothese']);
    }
}
