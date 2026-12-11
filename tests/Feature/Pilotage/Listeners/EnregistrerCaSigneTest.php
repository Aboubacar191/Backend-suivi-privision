<?php

namespace Tests\Feature\Pilotage\Listeners;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Events\DevisAccepte;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\ReponseDevis;
use Modules\Pilotage\Models\ProbabiliteHistorique;
use Tests\TestCase;

/**
 * RG-P15 — ADR-L5-05 point (4).
 * conventions.strategie_tests.test_des_ecouteurs points (a), (b) et (e).
 */
class EnregistrerCaSigneTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Tiers $tiers;

    private Utilisateur $utilisateur;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    public function test_module_inactif_ne_fait_rien_et_ne_leve_pas(): void
    {
        $piste = $this->creerPiste();
        $devis = $this->creerDevisEmis($piste, 3_000_000);

        app(ReponseDevis::class)->repondre($devis, 'accepte', $this->utilisateur, '2026-03-15');

        $devis->refresh();
        $this->assertSame('accepte', $devis->statut, "L'action d'origine aboutit meme module inactif.");
        $this->assertDatabaseCount('pilotage_probabilite_historique', 0);
    }

    /**
     * RG-P15 — probabilite figee a 1,0000, ca_pondere = valeur_piste.
     */
    public function test_module_actif_ecrit_une_ligne_avec_probabilite_un_et_ca_pondere_egal_a_la_valeur(): void
    {
        $this->activerPilotage();

        $piste = $this->creerPiste();
        $devis = $this->creerDevisEmis($piste, 3_000_000);

        app(ReponseDevis::class)->repondre($devis, 'accepte', $this->utilisateur, '2026-03-15');

        $this->assertDatabaseCount('pilotage_probabilite_historique', 1);
        $ligne = ProbabiliteHistorique::query()->sole();
        $this->assertSame($piste->getKey(), $ligne->piste_id);
        $this->assertSame('devis_accepte', $ligne->declencheur);
        $this->assertSame('1.0000', $ligne->probabilite);
        $this->assertSame(3_000_000, $ligne->valeur_piste);
        $this->assertSame(3_000_000, $ligne->ca_pondere, 'A 100 %, le CA pondere vaut la pleine valeur (RG-P15).');
        $this->assertSame('2026-03-15', $ligne->date->toDateString(), 'Date SAISIE d\'acceptation, jamais now().');
    }

    /**
     * RG-P15 — un rejeu ne doit JAMAIS deplacer le mois d'imputation du CA
     * signe, meme si le rejeu survient un autre jour (« now() » qui
     * bougerait le mois est explicitement proscrit par ADR-L5-05).
     */
    public function test_idempotence_un_rejeu_ne_deplace_jamais_le_mois_dimputation(): void
    {
        $this->activerPilotage();

        $piste = $this->creerPiste();

        $evenement = new DevisAccepte(
            devisId: 999_999,
            filialeId: $this->filiale->getKey(),
            pisteId: $piste->getKey(),
            montantHt: 3_000_000,
            devise: 'XOF',
            accepteLe: '2026-01-31',
            declencheurUtilisateurId: $this->utilisateur->getKey(),
        );

        event($evenement);

        // Le "rejeu" survient un autre jour, en fevrier : la ligne doit
        // rester imputee a janvier, jamais glisser sur la date de rejeu.
        $this->travelTo('2026-02-10 09:00:00');
        event($evenement);
        event($evenement);

        // Cinq tentatives produisent une ligne, pas cinq.
        $this->assertDatabaseCount('pilotage_probabilite_historique', 1);
        $ligne = ProbabiliteHistorique::query()->sole();
        $this->assertSame('2026-01-31', $ligne->date->toDateString(), 'Le mois d\'imputation ne bouge jamais au rejeu.');
    }

    private function activerPilotage(): void
    {
        ModuleFiliale::query()->create(['filiale_id' => $this->filiale->getKey(), 'module' => 'pilotage', 'actif' => true]);
    }

    private function creerPiste(): Piste
    {
        return Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'porteur_id' => $this->utilisateur->getKey(),
            'statut' => 'negociation',
        ]);
    }

    private function creerDevisEmis(Piste $piste, int $totalHt): Devis
    {
        return Devis::factory()->emis()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'total_ht' => $totalHt,
            'total_tva' => 0,
            'total_ttc' => $totalHt,
        ]);
    }
}
