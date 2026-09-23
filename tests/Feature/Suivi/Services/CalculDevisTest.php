<?php

namespace Tests\Feature\Suivi\Services;

use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Suivi\Services\CalculDevis;
use Tests\TestCase;

/**
 * ARCHI-L4 § ADR-L4-01 — RG-34. L'EXEMPLE DE REFERENCE EST FIGE ICI, tel que
 * produit par le contrat (opposable comme decision d'architecte) :
 * total_ht 4 441 250 · TVA 628 425 · TTC 5 069 675, remise globale 5,00 %.
 */
class CalculDevisTest extends TestCase
{
    private CalculDevis $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new CalculDevis;
    }

    public function test_exemple_de_reference_archi_l4(): void
    {
        // (1) q 2.00 x 1 500 000, remise 0 %, TVA 18 % -> ligne 3 000 000.
        $ligne1Total = $this->service->calculerLigne('2.00', 1_500_000, '0.00');
        $this->assertSame(3_000_000, $ligne1Total);

        // (2) q 3.00 x 250 000, remise 10 %, TVA 18 % -> ligne 675 000.
        $ligne2Total = $this->service->calculerLigne('3.00', 250_000, '10.00');
        $this->assertSame(675_000, $ligne2Total);

        // (3) q 1.00 x 1 000 000, remise 0 %, TVA 0 % (exonere) -> ligne 1 000 000.
        $ligne3Total = $this->service->calculerLigne('1.00', 1_000_000, '0.00');
        $this->assertSame(1_000_000, $ligne3Total);

        // (4) abonnement mensuel q 1.00 x 50 000, TVA 18 %, RECURRENT -> ligne 50 000.
        $ligne4Total = $this->service->calculerLigne('1.00', 50_000, '0.00');
        $this->assertSame(50_000, $ligne4Total);

        $lignes = [
            ['total_ht' => $ligne1Total, 'taux_tva' => '18.00', 'recurrent' => false, 'periodicite' => null],
            ['total_ht' => $ligne2Total, 'taux_tva' => '18.00', 'recurrent' => false, 'periodicite' => null],
            ['total_ht' => $ligne3Total, 'taux_tva' => '0.00', 'recurrent' => false, 'periodicite' => null],
            ['total_ht' => $ligne4Total, 'taux_tva' => '18.00', 'recurrent' => true, 'periodicite' => 'mensuel'],
        ];

        $totaux = $this->service->calculerTotaux($lignes, '5.00');

        $this->assertSame(4_441_250, $totaux['total_ht']);
        $this->assertSame(628_425, $totaux['total_tva']);
        $this->assertSame(5_069_675, $totaux['total_ttc']);
        $this->assertSame(50_000, $totaux['total_recurrent_mensuel_ht']);
    }

    public function test_arrondi_ligne_par_ligne_puis_somme_jamais_linverse(): void
    {
        // q=0.41 x 1 250 000 a 2,5 % de remise : la variante flottante mesuree
        // par ARCHI-L4 divergeait d'un franc (499 687 au lieu de 499 688).
        $total = $this->service->calculerLigne('0.41', 1_250_000, '2.50');

        $this->assertSame(499_688, $total);
    }

    public function test_tva_agregee_par_taux_distinct_sur_la_base_apres_remise_globale(): void
    {
        $ligneA = $this->service->calculerLigne('1.00', 100_000, '0.00'); // TVA 18 %
        $ligneB = $this->service->calculerLigne('1.00', 100_000, '0.00'); // TVA 9 %

        $totaux = $this->service->calculerTotaux([
            ['total_ht' => $ligneA, 'taux_tva' => '18.00', 'recurrent' => false, 'periodicite' => null],
            ['total_ht' => $ligneB, 'taux_tva' => '9.00', 'recurrent' => false, 'periodicite' => null],
        ], '0.00');

        // 18 % de 100 000 = 18 000 ; 9 % de 100 000 = 9 000 ; jamais 27 % d'un total agrege a 200 000.
        $this->assertSame(27_000, $totaux['total_tva']);
    }

    public function test_ligne_recurrente_annuelle_est_ramenee_au_mois(): void
    {
        // 120 000 FCFA annuels -> 10 000 FCFA mensuels, sans remise globale ni TVA (ADR-L4-01 lecture c).
        $ligne = $this->service->calculerLigne('1.00', 120_000, '0.00');

        $totaux = $this->service->calculerTotaux([
            ['total_ht' => $ligne, 'taux_tva' => '18.00', 'recurrent' => true, 'periodicite' => 'annuel'],
        ], '10.00');

        $this->assertSame(10_000, $totaux['total_recurrent_mensuel_ht']);
        // Le recurrent n'entre JAMAIS dans total_ht, meme avec une remise globale posee.
        $this->assertSame(0, $totaux['total_ht']);
        $this->assertSame(0, $totaux['total_tva']);
    }

    public function test_garde_de_debordement_leve_avant_toute_multiplication(): void
    {
        $this->expectException(DonneeInvalideMetier::class);

        try {
            $this->service->calculerLigne('10000.00', 1_000_000_000, '0.00');
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('montant_ligne_hors_bornes', $exception->codeMetier);

            throw $exception;
        }
    }

    public function test_devis_sans_lignes_ponctuelles_rend_des_totaux_nuls(): void
    {
        $totaux = $this->service->calculerTotaux([], '0.00');

        $this->assertSame(0, $totaux['total_ht']);
        $this->assertSame(0, $totaux['total_tva']);
        $this->assertSame(0, $totaux['total_ttc']);
        $this->assertSame(0, $totaux['total_recurrent_mensuel_ht']);
    }

    // -----------------------------------------------------------------
    // MISSION BACKEND-L4b — calculerVentilationTva() (API-L4
    // components.schemas.VentilationTva), ajout ADDITIF a ce service fige.
    // -----------------------------------------------------------------

    public function test_ventilation_tva_reprend_lexemple_de_reference_archi_l4(): void
    {
        $ligne1Total = $this->service->calculerLigne('2.00', 1_500_000, '0.00');
        $ligne2Total = $this->service->calculerLigne('3.00', 250_000, '10.00');
        $ligne3Total = $this->service->calculerLigne('1.00', 1_000_000, '0.00');
        $ligne4Total = $this->service->calculerLigne('1.00', 50_000, '0.00');

        $lignes = [
            ['total_ht' => $ligne1Total, 'taux_tva' => '18.00', 'recurrent' => false, 'periodicite' => null],
            ['total_ht' => $ligne2Total, 'taux_tva' => '18.00', 'recurrent' => false, 'periodicite' => null],
            ['total_ht' => $ligne3Total, 'taux_tva' => '0.00', 'recurrent' => false, 'periodicite' => null],
            ['total_ht' => $ligne4Total, 'taux_tva' => '18.00', 'recurrent' => true, 'periodicite' => 'mensuel'],
        ];

        $ventilation = $this->service->calculerVentilationTva($lignes, '5.00');

        // Triee par taux CROISSANT : 0.00 (exonere) avant 18.00. La somme
        // des montant_tva egale le total_tva agrege (628 425).
        $this->assertSame([
            ['taux_tva' => '0.00', 'base_ht' => 950_000, 'montant_tva' => 0],
            ['taux_tva' => '18.00', 'base_ht' => 3_491_250, 'montant_tva' => 628_425],
        ], $ventilation);
    }

    public function test_ventilation_tva_ignore_les_lignes_recurrentes(): void
    {
        $ligne = $this->service->calculerLigne('1.00', 100_000, '0.00');

        $ventilation = $this->service->calculerVentilationTva([
            ['total_ht' => $ligne, 'taux_tva' => '18.00', 'recurrent' => true, 'periodicite' => 'mensuel'],
        ], '0.00');

        $this->assertSame([], $ventilation);
    }

    public function test_ventilation_tva_devis_sans_lignes_ponctuelles_rend_un_tableau_vide(): void
    {
        $this->assertSame([], $this->service->calculerVentilationTva([], '0.00'));
    }
}
