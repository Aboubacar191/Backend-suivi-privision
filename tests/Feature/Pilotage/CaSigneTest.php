<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Services\CaSigne;
use Tests\TestCase;

/**
 * RG-P15 — Total HT du devis ACCEPTE (jamais ses versions anterieures),
 * rattache au mois de date_acceptation. « affaires » = nombre de ces memes
 * devis acceptes (ADR-L6-03).
 */
class CaSigneTest extends TestCase
{
    use RefreshDatabase;

    private CaSigne $service;

    private Filiale $filiale;

    private Piste $piste;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(CaSigne::class);

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $commercial->getKey(),
        ]);
    }

    private function creerDevisAccepte(string $dateAcceptation, int $totalHt, int $totalRecurrent = 0): Devis
    {
        return Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'statut' => 'accepte',
            'date_emission' => $dateAcceptation,
            'date_acceptation' => $dateAcceptation,
            'total_ht' => $totalHt,
            'total_recurrent_mensuel_ht' => $totalRecurrent,
        ]);
    }

    public function test_rattache_le_total_ht_au_mois_de_lacceptation(): void
    {
        $this->creerDevisAccepte('2026-03-15', 5_000_000);

        $resultat = $this->service->parMois($this->filiale->getKey(), Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'));

        $this->assertSame(5_000_000, $resultat['2026-03-01']['ca_signe']);
        $this->assertSame(1, $resultat['2026-03-01']['affaires']);
    }

    public function test_ajoute_le_recurrent_multiplie_par_la_duree_de_comptabilisation(): void
    {
        // Defaut ParametresFilialeParDefaut : 12 mois.
        $this->creerDevisAccepte('2026-03-15', 5_000_000, 100_000);

        $resultat = $this->service->parMois($this->filiale->getKey(), Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'));

        $this->assertSame(5_000_000 + 100_000 * 12, $resultat['2026-03-01']['ca_signe']);
    }

    public function test_deux_devis_acceptes_le_meme_mois_saccumulent(): void
    {
        $this->creerDevisAccepte('2026-03-05', 1_000_000);
        $this->creerDevisAccepte('2026-03-20', 2_000_000);

        $resultat = $this->service->parMois($this->filiale->getKey(), Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'));

        $this->assertSame(3_000_000, $resultat['2026-03-01']['ca_signe']);
        $this->assertSame(2, $resultat['2026-03-01']['affaires']);
    }

    public function test_ignore_les_devis_non_acceptes(): void
    {
        Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'statut' => 'emis',
            'date_emission' => '2026-03-01',
            'date_acceptation' => null,
            'total_ht' => 9_000_000,
        ]);

        $resultat = $this->service->parMois($this->filiale->getKey(), Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'));

        $this->assertArrayNotHasKey('2026-03-01', $resultat);
    }

    public function test_ignore_les_devis_dune_autre_filiale(): void
    {
        $autreGroupe = Groupe::factory()->create();
        $autreFiliale = Filiale::factory()->for($autreGroupe)->create();
        $autreTiers = Tiers::factory()->create(['filiale_id' => $autreFiliale->getKey()]);
        $autrePiste = Piste::factory()->create(['filiale_id' => $autreFiliale->getKey(), 'tiers_id' => $autreTiers->getKey()]);
        Devis::factory()->create([
            'filiale_id' => $autreFiliale->getKey(),
            'piste_id' => $autrePiste->getKey(),
            'statut' => 'accepte',
            'date_emission' => '2026-03-01',
            'date_acceptation' => '2026-03-01',
            'total_ht' => 9_000_000,
        ]);

        $resultat = $this->service->parMois($this->filiale->getKey(), Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'));

        $this->assertSame([], $resultat);
    }

    public function test_une_periode_sans_devis_accepte_rend_un_tableau_vide(): void
    {
        $resultat = $this->service->parMois($this->filiale->getKey(), Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'));

        $this->assertSame([], $resultat);
    }
}
