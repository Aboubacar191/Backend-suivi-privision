<?php

namespace Tests\Feature\Core\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\IndicateursCommerciaux;
use Tests\TestCase;

/**
 * ARCHI-L7 seuil couverture_services_de_calcul = 100, perimetre EXACT :
 * Modules\Core\Services\IndicateursCommerciaux. CE FICHIER COMPLETE
 * tests/Feature/Suivi/TableauxDeBordSuiviHttpTest.php (preuve HTTP des DEUX
 * memes grandeurs, route + Policy + composition Suivi) par une preuve
 * DIRECTE du SERVICE, seule maniere d'atteindre certaines branches
 * INATTEIGNABLES par la route (porteurIds vide : Modules\Suivi\Services\
 * TableauDeBord::parCommercial() court-circuite deja AVANT d'appeler
 * IndicateursCommerciaux::parPorteur() dans ce cas, ADDENDUM mission
 * BACKEND-suivi, Ecart 1 « Devis emis et acceptes par mois » et Ecart 2
 * « Par commercial », 12/10/2026).
 */
class IndicateursCommerciauxEvolutionEtParPorteurTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-12 10:00:00'));

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
    }

    private function service(): IndicateursCommerciaux
    {
        return app(IndicateursCommerciaux::class);
    }

    // ==================================================================
    // evolutionMensuelle() — Ecart 1
    // ==================================================================

    public function test_evolution_mensuelle_rend_six_mois_ordonnes_avec_zero_pour_un_mois_sans_devis(): void
    {
        $tiers = Tiers::factory()->for($this->filiale, 'filiale')->create();
        $piste = Piste::factory()->for($this->filiale, 'filiale')->for($tiers, 'tiers')->create();

        // Mois courant (ancrage par defaut) : un devis emis, un devis accepte.
        Devis::factory()->for($this->filiale, 'filiale')->for($piste, 'piste')->emis()->create([
            'date_emission' => '2026-10-05',
        ]);
        Devis::factory()->for($this->filiale, 'filiale')->for($piste, 'piste')->emis()->create([
            'statut' => 'accepte', 'date_emission' => '2026-09-20', 'date_acceptation' => '2026-10-03',
        ]);

        // Deux mois plus tot : un devis emis, aucun accepte.
        Devis::factory()->for($this->filiale, 'filiale')->for($piste, 'piste')->emis()->create([
            'date_emission' => '2026-08-11',
        ]);

        // HORS FENETRE (sept mois avant l'ancrage) : ne doit apparaitre nulle part.
        Devis::factory()->for($this->filiale, 'filiale')->for($piste, 'piste')->emis()->create([
            'date_emission' => '2026-01-10',
        ]);

        $resultat = $this->service()->evolutionMensuelle([$this->filiale->getKey()], [
            'equipe_id' => null, 'commercial_id' => null, 'du' => null, 'au' => null,
        ]);

        $this->assertCount(6, $resultat);
        $this->assertSame(
            ['2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10'],
            array_column($resultat, 'mois')
        );

        $parMois = array_combine(array_column($resultat, 'mois'), $resultat);

        $this->assertSame(1, $parMois['2026-10']['devis_emis']);
        $this->assertSame(1, $parMois['2026-10']['devis_acceptes']);
        $this->assertSame(1, $parMois['2026-08']['devis_emis']);
        $this->assertSame(0, $parMois['2026-08']['devis_acceptes']);
        // Mois SANS AUCUN devis : present dans la liste, jamais absent, a 0/0.
        $this->assertSame(['devis_emis' => 0, 'devis_acceptes' => 0], [
            'devis_emis' => $parMois['2026-05']['devis_emis'],
            'devis_acceptes' => $parMois['2026-05']['devis_acceptes'],
        ]);
        $this->assertSame(['devis_emis' => 0, 'devis_acceptes' => 0], [
            'devis_emis' => $parMois['2026-06']['devis_emis'],
            'devis_acceptes' => $parMois['2026-06']['devis_acceptes'],
        ]);

        // ADDENDUM (mission BI commercial, 14/10/2026) — 'devis_emis_montant'
        // ADDITIF, GROUPE PAR date_emission (PAS par date_acceptation) :
        // le devis ACCEPTE ci-dessus a ete EMIS en SEPTEMBRE (2026-09-20),
        // il contribue donc au montant de SEPTEMBRE, pas d'octobre — octobre
        // ne porte QUE le premier devis (1 000 000).
        $this->assertSame(1_000_000, $parMois['2026-10']['devis_emis_montant']);
        $this->assertSame(1_000_000, $parMois['2026-09']['devis_emis_montant']);
        $this->assertSame(1_000_000, $parMois['2026-08']['devis_emis_montant']);
        $this->assertSame(0, $parMois['2026-05']['devis_emis_montant']);
    }

    public function test_evolution_mensuelle_ancre_la_fenetre_sur_au_quand_il_est_fourni(): void
    {
        $tiers = Tiers::factory()->for($this->filiale, 'filiale')->create();
        $piste = Piste::factory()->for($this->filiale, 'filiale')->for($tiers, 'tiers')->create();

        Devis::factory()->for($this->filiale, 'filiale')->for($piste, 'piste')->emis()->create([
            'date_emission' => '2026-07-14',
        ]);

        $resultat = $this->service()->evolutionMensuelle([$this->filiale->getKey()], [
            'equipe_id' => null, 'commercial_id' => null, 'du' => null, 'au' => '2026-07-20',
        ]);

        // Ancrage sur ?au (juillet), PAS sur le mois courant (octobre, date gelee ci-dessus) :
        // la fenetre se termine en juillet, pas en octobre.
        $this->assertSame(
            ['2026-02', '2026-03', '2026-04', '2026-05', '2026-06', '2026-07'],
            array_column($resultat, 'mois')
        );

        $parMois = array_combine(array_column($resultat, 'mois'), $resultat);
        $this->assertSame(1, $parMois['2026-07']['devis_emis']);
    }

    public function test_evolution_mensuelle_perimetre_vide_rend_six_mois_a_zero(): void
    {
        $resultat = $this->service()->evolutionMensuelle([], [
            'equipe_id' => null, 'commercial_id' => null, 'du' => null, 'au' => null,
        ]);

        $this->assertCount(6, $resultat);
        foreach ($resultat as $ligne) {
            $this->assertSame(0, $ligne['devis_emis']);
            $this->assertSame(0, $ligne['devis_emis_montant']);
            $this->assertSame(0, $ligne['devis_acceptes']);
            $this->assertSame(0, $ligne['devis_acceptes_montant']);
        }
    }

    /**
     * ADDENDUM (mission BI dirigeant_groupe, 15/10/2026, decision
     * utilisateur explicite) — 'devis_acceptes_montant', AJOUT SYMETRIQUE
     * de 'devis_emis_montant' : SOMME de total_ht sur LE MEME ENSEMBLE que
     * 'devis_acceptes' (statut='accepte', GROUPE PAR date_acceptation, PAS
     * par date_emission).
     */
    public function test_evolution_mensuelle_devis_acceptes_montant_somme_le_meme_ensemble_que_devis_acceptes(): void
    {
        $tiers = Tiers::factory()->for($this->filiale, 'filiale')->create();
        $piste = Piste::factory()->for($this->filiale, 'filiale')->for($tiers, 'tiers')->create();

        // DEUX devis ACCEPTES en octobre (date_acceptation, mois courant) :
        // leur SOMME de total_ht doit se retrouver dans devis_acceptes_montant.
        Devis::factory()->for($this->filiale, 'filiale')->for($piste, 'piste')->emis()->create([
            'statut' => 'accepte', 'date_emission' => '2026-09-20', 'date_acceptation' => '2026-10-03', 'total_ht' => 3_000_000,
        ]);
        Devis::factory()->for($this->filiale, 'filiale')->for($piste, 'piste')->emis()->create([
            'statut' => 'accepte', 'date_emission' => '2026-10-01', 'date_acceptation' => '2026-10-10', 'total_ht' => 2_000_000,
        ]);
        // EMIS, JAMAIS ACCEPTE, montant tres different : NE DOIT PAS compter
        // dans devis_acceptes_montant (meme s'il contribue a devis_emis_montant).
        Devis::factory()->for($this->filiale, 'filiale')->for($piste, 'piste')->emis()->create([
            'date_emission' => '2026-10-05', 'total_ht' => 9_000_000,
        ]);
        // ACCEPTE un mois different (aout) : NE DOIT PAS contaminer octobre.
        Devis::factory()->for($this->filiale, 'filiale')->for($piste, 'piste')->emis()->create([
            'statut' => 'accepte', 'date_emission' => '2026-07-15', 'date_acceptation' => '2026-08-02', 'total_ht' => 1_500_000,
        ]);

        $resultat = $this->service()->evolutionMensuelle([$this->filiale->getKey()], [
            'equipe_id' => null, 'commercial_id' => null, 'du' => null, 'au' => null,
        ]);

        $parMois = array_combine(array_column($resultat, 'mois'), $resultat);

        $this->assertSame(2, $parMois['2026-10']['devis_acceptes']);
        $this->assertSame(5_000_000, $parMois['2026-10']['devis_acceptes_montant']);
        $this->assertSame(1, $parMois['2026-08']['devis_acceptes']);
        $this->assertSame(1_500_000, $parMois['2026-08']['devis_acceptes_montant']);
        // Mois SANS AUCUN devis accepte : 0, JAMAIS absent.
        $this->assertSame(0, $parMois['2026-05']['devis_acceptes_montant']);
    }

    // ==================================================================
    // parPorteur() — Ecart 2
    // ==================================================================

    public function test_par_porteur_rend_les_trois_grandeurs_groupees_par_porteur_jamais_melangees(): void
    {
        $alice = Utilisateur::factory()->for($this->filiale, 'filiale')->create();
        $bob = Utilisateur::factory()->for($this->filiale, 'filiale')->create();
        $tiers = Tiers::factory()->for($this->filiale, 'filiale')->create();

        $pisteAlice = Piste::factory()->for($this->filiale, 'filiale')->for($tiers, 'tiers')->for($alice, 'porteur')->create([
            'date_premier_contact' => '2026-01-01',
        ]);
        Devis::factory()->for($this->filiale, 'filiale')->for($pisteAlice, 'piste')->emis()->create([
            'statut' => 'accepte', 'date_emission' => '2026-02-01', 'remise_globale' => '10.00',
        ]);
        Devis::factory()->for($this->filiale, 'filiale')->for($pisteAlice, 'piste')->emis()->create([
            'date_emission' => '2026-02-10',
        ]);

        $pisteBob = Piste::factory()->for($this->filiale, 'filiale')->for($tiers, 'tiers')->for($bob, 'porteur')->create([
            'date_premier_contact' => '2026-03-01',
        ]);
        Devis::factory()->for($this->filiale, 'filiale')->for($pisteBob, 'piste')->emis()->create([
            'date_emission' => '2026-03-20',
        ]);

        $resultat = $this->service()->parPorteur([$this->filiale->getKey()], [
            'equipe_id' => null, 'commercial_id' => null, 'du' => null, 'au' => null,
        ], [$alice->getKey(), $bob->getKey()]);

        // Alice : 1 devis accepte sur 2 emis -> 0.5000, remise 10 % sur
        // SON SEUL devis accepte, Bob SANS AUCUN devis accepte.
        $this->assertSame('0.5000', $resultat[$alice->getKey()]['taux_transformation']['valeur']);
        $this->assertSame(1, $resultat[$alice->getKey()]['taux_transformation']['numerateur']);
        $this->assertSame(2, $resultat[$alice->getKey()]['taux_transformation']['denominateur']);
        $this->assertSame('0.1000', $resultat[$alice->getKey()]['remise_moyenne_consentie_taux']['valeur']);

        $this->assertSame('0.0000', $resultat[$bob->getKey()]['taux_transformation']['valeur']);
        $this->assertSame(0, $resultat[$bob->getKey()]['taux_transformation']['numerateur']);
        $this->assertSame(1, $resultat[$bob->getKey()]['taux_transformation']['denominateur']);
        // Bob N'A AUCUN DEVIS ACCEPTE : remise JAMAIS DEVINEE, null plutot que 0.
        $this->assertNull($resultat[$bob->getKey()]['remise_moyenne_consentie_taux']['valeur']);
        $this->assertSame(0, $resultat[$bob->getKey()]['remise_moyenne_consentie_taux']['denominateur']);

        // DELAI : jamais confondu entre les deux porteurs.
        $this->assertSame(31, $resultat[$alice->getKey()]['delai_moyen_premier_contact_offre_jours']['valeur']);
        $this->assertSame(19, $resultat[$bob->getKey()]['delai_moyen_premier_contact_offre_jours']['valeur']);
    }

    public function test_par_porteur_rend_une_ligne_a_vide_pour_un_porteur_sans_aucune_donnee(): void
    {
        $sansDonnee = Utilisateur::factory()->for($this->filiale, 'filiale')->create();

        $resultat = $this->service()->parPorteur([$this->filiale->getKey()], [
            'equipe_id' => null, 'commercial_id' => null, 'du' => null, 'au' => null,
        ], [$sansDonnee->getKey()]);

        // JAMAIS UNE CLE ABSENTE : un porteur sans aucune donnee est
        // l'information cherchee (meme philosophie que ChargePortefeuille::
        // pourCommerciaux()).
        $this->assertArrayHasKey($sansDonnee->getKey(), $resultat);
        $this->assertSame(
            ['valeur' => null, 'numerateur' => 0, 'denominateur' => 0],
            $resultat[$sansDonnee->getKey()]['taux_transformation']
        );
        $this->assertSame(
            ['valeur' => null, 'numerateur' => 0, 'denominateur' => 0],
            $resultat[$sansDonnee->getKey()]['delai_moyen_premier_contact_offre_jours']
        );
        $this->assertSame(
            ['valeur' => null, 'numerateur' => 0, 'denominateur' => 0],
            $resultat[$sansDonnee->getKey()]['remise_moyenne_consentie_taux']
        );
    }

    public function test_par_porteur_perimetre_vide_rend_une_ligne_a_vide_par_porteur_demande(): void
    {
        $resultat = $this->service()->parPorteur([], [
            'equipe_id' => null, 'commercial_id' => null, 'du' => null, 'au' => null,
        ], [42, 43]);

        $this->assertSame([42, 43], array_keys($resultat));
        foreach ($resultat as $ligne) {
            $this->assertNull($ligne['taux_transformation']['valeur']);
            $this->assertNull($ligne['delai_moyen_premier_contact_offre_jours']['valeur']);
            $this->assertNull($ligne['remise_moyenne_consentie_taux']['valeur']);
        }
    }

    public function test_par_porteur_liste_de_porteurs_vide_rend_un_tableau_vide(): void
    {
        $resultat = $this->service()->parPorteur([$this->filiale->getKey()], [
            'equipe_id' => null, 'commercial_id' => null, 'du' => null, 'au' => null,
        ], []);

        $this->assertSame([], $resultat);
    }

    // ==================================================================
    // devisEmisAgregat() / tauxDepuisCompteurs() — mission BI commercial,
    // 14/10/2026 (fiche commerciale, GET /suivi/tableaux-de-bord/commercial/
    // fiche)
    // ==================================================================

    public function test_devis_emis_agregat_restreint_par_commercial_id_et_fenetre(): void
    {
        $alice = Utilisateur::factory()->for($this->filiale, 'filiale')->create();
        $bob = Utilisateur::factory()->for($this->filiale, 'filiale')->create();
        $tiers = Tiers::factory()->for($this->filiale, 'filiale')->create();

        $pisteAlice = Piste::factory()->for($this->filiale, 'filiale')->for($tiers, 'tiers')->for($alice, 'porteur')->create();
        Devis::factory()->for($this->filiale, 'filiale')->for($pisteAlice, 'piste')->emis()->create([
            'date_emission' => '2026-10-05', 'total_ht' => 2_000_000,
        ]);
        // HORS FENETRE : ne doit pas contribuer.
        Devis::factory()->for($this->filiale, 'filiale')->for($pisteAlice, 'piste')->emis()->create([
            'date_emission' => '2026-01-01', 'total_ht' => 9_000_000,
        ]);

        $pisteBob = Piste::factory()->for($this->filiale, 'filiale')->for($tiers, 'tiers')->for($bob, 'porteur')->create();
        Devis::factory()->for($this->filiale, 'filiale')->for($pisteBob, 'piste')->emis()->create([
            'date_emission' => '2026-10-06', 'total_ht' => 500_000,
        ]);

        $resultat = $this->service()->devisEmisAgregat([$this->filiale->getKey()], [
            'equipe_id' => null, 'commercial_id' => $alice->getKey(), 'du' => '2026-10-01', 'au' => '2026-10-31',
        ]);

        $this->assertSame(['nombre' => 1, 'montant_total_ht' => 2_000_000], $resultat);
    }

    public function test_devis_emis_agregat_perimetre_vide_rend_zero(): void
    {
        $this->assertSame(
            ['nombre' => 0, 'montant_total_ht' => 0],
            $this->service()->devisEmisAgregat([], ['equipe_id' => null, 'commercial_id' => null, 'du' => null, 'au' => null])
        );
    }

    public function test_devis_emis_agregat_sans_aucun_devis_rend_zero(): void
    {
        $this->assertSame(
            ['nombre' => 0, 'montant_total_ht' => 0],
            $this->service()->devisEmisAgregat([$this->filiale->getKey()], ['equipe_id' => null, 'commercial_id' => null, 'du' => null, 'au' => null])
        );
    }

    public function test_taux_depuis_compteurs_relaie_la_meme_formule_qu_un_indicateur_taux(): void
    {
        $this->assertSame(
            ['valeur' => '0.5000', 'numerateur' => 1, 'denominateur' => 2],
            $this->service()->tauxDepuisCompteurs(1, 2)
        );
        // Denominateur nul -> null, JAMAIS 0.0000 (meme doctrine qu'ailleurs).
        $this->assertSame(
            ['valeur' => null, 'numerateur' => 0, 'denominateur' => 0],
            $this->service()->tauxDepuisCompteurs(0, 0)
        );
    }
}
