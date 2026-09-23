<?php

namespace Tests\Unit\Pilotage;

use Illuminate\Support\Carbon;
use Modules\Pilotage\Services\CalculRythme;
use Tests\TestCase;

/**
 * RG-P16 — docs/calculs.md § 5, docs/tests.md § 1 (« le retard du mois N
 * augmente le rythme des mois suivants »). FONCTION PURE : ne persiste rien.
 * JAMAIS requis_total / duree_totale — le retard doit augmenter l'effort
 * restant.
 */
class CalculRythmeTest extends TestCase
{
    private CalculRythme $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new CalculRythme;

        Carbon::setTestNow(Carbon::parse('2026-01-01'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_une_periode_sans_retard_rend_le_requis_reparti_sur_les_mois_restants(): void
    {
        // reste a faire 120, 12 mois restants (date_fin dans 12 mois pleins)
        // -> ceilDiv(120, 12) = 10.
        $dateFin = Carbon::parse('2027-01-01');

        $rythme = $this->service->rythme(requisTotal: 120, realiseADate: 0, dateFin: $dateFin);

        $this->assertSame(10, $rythme);
    }

    public function test_un_retard_sur_le_mois_precedent_augmente_le_rythme_des_mois_suivants(): void
    {
        $dateFin = Carbon::parse('2027-01-01');

        // Sans retard : reste 111 sur 12 mois -> ceilDiv(111, 12) = 10.
        $sansRetard = $this->service->rythme(requisTotal: 121, realiseADate: 10, dateFin: $dateFin);
        $this->assertSame(10, $sansRetard);

        // Avec un mois manque (realise 0 au lieu de 10, meme duree
        // restante) : reste 121 sur 12 mois -> ceilDiv(121, 12) = 11, STRICTEMENT
        // superieur : le retard augmente bien l'effort restant.
        $avecRetard = $this->service->rythme(requisTotal: 121, realiseADate: 0, dateFin: $dateFin);
        $this->assertSame(11, $avecRetard);
        $this->assertGreaterThan($sansRetard, $avecRetard);

        // Cas explicite ou le retard se voit a duree restante EGALE : moins
        // de realise -> reste a faire plus grand -> rythme plus grand.
        $rythmeFaibleRealise = $this->service->rythme(requisTotal: 120, realiseADate: 5, dateFin: $dateFin);
        $rythmeRealiseEleve = $this->service->rythme(requisTotal: 120, realiseADate: 50, dateFin: $dateFin);
        $this->assertGreaterThan($rythmeRealiseEleve, $rythmeFaibleRealise);
    }

    public function test_jamais_requis_total_divise_par_la_duree_totale(): void
    {
        // Le 1er du mois, a mi-periode (6 mois restants sur une periode de
        // 12), avec un retard de moitie du requis, le rythme calcule sur le
        // RESTE et les MOIS RESTANTS doit etre superieur au requis_total /
        // duree_totale naif.
        $dateFin = Carbon::parse('2026-07-01');

        $rythme = $this->service->rythme(requisTotal: 120, realiseADate: 0, dateFin: $dateFin);

        $rythmeNaifSurDureeTotale = intdiv(120, 12);

        $this->assertGreaterThan($rythmeNaifSurDureeTotale, $rythme);
    }

    public function test_le_dernier_mois_de_la_periode_ne_divise_jamais_par_zero(): void
    {
        // date_fin = aujourd'hui : moisRestants = 0 en toute rigueur, mais le
        // minimum impose est 1 (sans quoi la division explose le dernier
        // jour de la periode, jour le plus consulte).
        $dateFin = Carbon::parse('2026-01-01');

        $rythme = $this->service->rythme(requisTotal: 30, realiseADate: 0, dateFin: $dateFin);

        $this->assertSame(30, $rythme);
    }

    public function test_une_date_fin_passee_ne_divise_jamais_par_zero(): void
    {
        $dateFin = Carbon::parse('2025-06-01');

        $rythme = $this->service->rythme(requisTotal: 30, realiseADate: 0, dateFin: $dateFin);

        $this->assertSame(30, $rythme);
    }

    public function test_un_reste_a_faire_negatif_ou_nul_rend_un_rythme_nul(): void
    {
        $dateFin = Carbon::parse('2027-01-01');

        $this->assertSame(0, $this->service->rythme(requisTotal: 100, realiseADate: 150, dateFin: $dateFin));
        $this->assertSame(0, $this->service->rythme(requisTotal: 100, realiseADate: 100, dateFin: $dateFin));
    }
}
