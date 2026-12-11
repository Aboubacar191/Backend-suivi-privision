<?php

namespace Tests\Feature\Pilotage\Listeners;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Events\DevisEmis;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\EmissionDevis;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\EtapeBareme;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Models\ProbabiliteHistorique;
use Tests\TestCase;

/**
 * RG-P11 — ADR-L5-05 point (3).
 * conventions.strategie_tests.test_des_ecouteurs points (a), (b) et (c).
 */
class MajValeurPisteTest extends TestCase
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
        $this->creerEntree($piste, 4_200_000);
        $devis = $this->creerDevisBrouillon($piste, 2_500_000);

        app(EmissionDevis::class)->emettre($devis, $this->utilisateur);

        $devis->refresh();
        $this->assertSame('emis', $devis->statut, "L'action d'origine aboutit meme module inactif.");
        $this->assertDatabaseCount('pilotage_probabilite_historique', 0);
    }

    /**
     * SORTIE SILENCIEUSE : cet ecouteur SUPPOSE une entree au pipeline pour
     * produire une probabilite exploitable (ADR-L5-05).
     */
    public function test_sans_entree_au_pipeline_ne_fait_rien(): void
    {
        $this->activerPilotage();

        $piste = $this->creerPiste();
        $devis = $this->creerDevisBrouillon($piste, 2_500_000);

        app(EmissionDevis::class)->emettre($devis, $this->utilisateur);

        $this->assertDatabaseCount('pilotage_probabilite_historique', 0);
    }

    /**
     * RG-P11 — N'ECRASE JAMAIS montant_estime, et ecrit une ligne
     * d'historique portant le CA pondere derive.
     */
    public function test_module_actif_ecrit_une_ligne_dhistorique_sans_ecraser_le_montant_estime(): void
    {
        $this->activerPilotage();

        $piste = $this->creerPiste();
        $entree = $this->creerEntree($piste, 4_200_000);
        $devis = $this->creerDevisBrouillon($piste, 2_500_000);

        app(EmissionDevis::class)->emettre($devis, $this->utilisateur);

        $entree->refresh();
        $this->assertSame(4_200_000, $entree->montant_estime, 'RG-P11 : montant_estime figé tant que le devis reste une valeur derivee.');

        $this->assertDatabaseCount('pilotage_probabilite_historique', 1);
        $ligne = ProbabiliteHistorique::query()->sole();
        $this->assertSame($piste->getKey(), $ligne->piste_id);
        $this->assertSame('devis_emis', $ligne->declencheur);
        $this->assertSame('0.0500', $ligne->probabilite, 'Sans evaluation, CalculProbabilite rend la base.');
        $this->assertSame(2_500_000, $ligne->valeur_piste, 'ValeurPiste bascule sur le devis actif (RG-P11).');
        // ca_pondere = intdiv(2 500 000 x 500 + 5000, 10000) = 125 000.
        $this->assertSame(125_000, $ligne->ca_pondere);
        $this->assertSame($devis->date_emission->toDateString(), $ligne->date->toDateString());
    }

    /**
     * IDEMPOTENCE — un rejeu (tries = 5) reproduit la meme cle naturelle
     * (piste_id, declencheur, date) et n'ajoute AUCUNE ligne supplementaire.
     */
    public function test_rejeu_trois_fois_du_meme_evenement_ne_produit_quune_seule_ligne(): void
    {
        $this->activerPilotage();

        $piste = $this->creerPiste();
        $this->creerEntree($piste, 4_200_000);

        $evenement = new DevisEmis(
            devisId: 999_999,
            filialeId: $this->filiale->getKey(),
            pisteId: $piste->getKey(),
            montantHt: 2_500_000,
            devise: 'XOF',
            emisLe: '2026-03-15',
            declencheurUtilisateurId: $this->utilisateur->getKey(),
        );

        event($evenement);
        event($evenement);
        event($evenement);

        // Cinq tentatives produisent une ligne, pas cinq.
        $this->assertDatabaseCount('pilotage_probabilite_historique', 1);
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
            'statut' => 'en_cours',
        ]);
    }

    private function creerEntree(Piste $piste, int $montantEstime): EntreePipeline
    {
        $ligneOffre = LigneOffre::create([
            'filiale_id' => $this->filiale->getKey(),
            'libelle' => 'Etudes '.$piste->getKey(),
            'created_by' => $this->utilisateur->getKey(),
            'updated_by' => $this->utilisateur->getKey(),
        ]);

        $bareme = BaremeEntree::create([
            'filiale_id' => $this->filiale->getKey(),
            'auteur_id' => $this->utilisateur->getKey(),
            'version' => 1,
            'date_effet' => '2026-01-01',
            'statut' => 'actif',
            'created_by' => $this->utilisateur->getKey(),
            'updated_by' => $this->utilisateur->getKey(),
        ]);

        $etape = EtapeBareme::create([
            'filiale_id' => $this->filiale->getKey(),
            'bareme_id' => $bareme->getKey(),
            'rang' => 1,
            'libelle' => 'Qualification',
            'proba_avec_concurrence' => '0.0500',
            'proba_sans_concurrence' => '0.0500',
            'created_by' => $this->utilisateur->getKey(),
            'updated_by' => $this->utilisateur->getKey(),
        ]);

        return EntreePipeline::create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'ligne_offre_id' => $ligneOffre->getKey(),
            'date_entree' => '2026-01-15',
            'bareme_id' => $bareme->getKey(),
            'etape_bareme_id' => $etape->getKey(),
            'concurrence_a_entree' => 'non',
            'probabilite_base' => '0.0500',
            'plafond' => '0.9000',
            'auteur_id' => $this->utilisateur->getKey(),
            'montant_estime' => $montantEstime,
            'created_by' => $this->utilisateur->getKey(),
            'updated_by' => $this->utilisateur->getKey(),
        ]);
    }

    private function creerDevisBrouillon(Piste $piste, int $totalHt): Devis
    {
        return Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'statut' => 'brouillon',
            'version' => 1,
            'total_ht' => $totalHt,
            'total_tva' => 0,
            'total_ttc' => $totalHt,
            'total_recurrent_mensuel_ht' => 0,
            'devise' => 'XOF',
        ]);
    }
}
