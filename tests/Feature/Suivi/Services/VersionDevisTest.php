<?php

namespace Tests\Feature\Suivi\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\LigneDevis;
use Modules\Suivi\Services\VersionDevis;
use Tests\TestCase;

/**
 * MISSION BACKEND-L4b — Modules\Suivi\Services\VersionDevis::creer. RG-14,
 * RG-33 : seule sortie d'un devis FIGE.
 */
class VersionDevisTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Utilisateur $auteur;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    private function devisFige(string $statutFinal = 'valide'): Devis
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'porteur_id' => $this->auteur->getKey()]);

        // ADR-L4-05 consequences_acceptees (2) : « les factories et seeders
        // devront creer un devis en brouillon PUIS le faire basculer » — le
        // trigger trg_ligne_devis_immuable refuse toute ecriture de ligne
        // des que le devis parent n'est plus brouillon/en_validation.
        $devis = Devis::factory()->for($piste)->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'brouillon',
            'created_by' => $this->auteur->getKey(),
            'total_ht' => 100_000,
            'total_tva' => 18_000,
            'total_ttc' => 118_000,
            'remise_globale' => '5.00',
        ]);

        LigneDevis::factory()->for($devis, 'devis')->create([
            'filiale_id' => $this->filiale->getKey(),
            'designation' => 'Ligne source',
            'quantite' => '1.00',
            'prix_unitaire_ht' => 100_000,
            'taux_tva' => '18.00',
            'total_ht' => 95_000,
        ]);

        $devis->numero = 'ABJ-DEV-2026-0001';
        $devis->statut = $statutFinal;
        $devis->save();

        return $devis;
    }

    public function test_creer_nait_en_brouillon_sans_numero_et_copie_les_totaux(): void
    {
        $source = $this->devisFige();

        $version = (new VersionDevis)->creer($source, $this->auteur);

        $this->assertNotSame($source->getKey(), $version->getKey());
        $this->assertSame('brouillon', $version->statut);
        $this->assertNull($version->numero);
        $this->assertSame($source->getKey(), $version->parent_id);
        $this->assertSame(2, $version->version);
        $this->assertSame(100_000, $version->total_ht);
        $this->assertSame('5.00', (string) $version->remise_globale);
    }

    public function test_creer_copie_les_lignes_par_valeurs_pas_par_reference(): void
    {
        $source = $this->devisFige();

        $version = (new VersionDevis)->creer($source, $this->auteur);

        $lignesVersion = LigneDevis::query()->where('devis_id', $version->getKey())->get();
        $this->assertCount(1, $lignesVersion);
        $this->assertSame('Ligne source', $lignesVersion->first()->designation);
        $this->assertNotSame(
            LigneDevis::query()->where('devis_id', $source->getKey())->first()->getKey(),
            $lignesVersion->first()->getKey(),
        );
    }

    public function test_creer_passe_la_source_au_statut_remplace(): void
    {
        $source = $this->devisFige();

        (new VersionDevis)->creer($source, $this->auteur);

        $source->refresh();
        $this->assertSame('remplace', $source->statut);
    }

    public function test_creer_refuse_une_source_deja_remplacee(): void
    {
        $source = $this->devisFige();
        $source->statut = 'remplace';
        $source->save();

        $this->expectException(ConflitDonnees::class);

        try {
            (new VersionDevis)->creer($source, $this->auteur);
        } catch (ConflitDonnees $exception) {
            $this->assertSame('devis_non_modifiable', $exception->codeMetier);

            throw $exception;
        }
    }

    public function test_creer_refuse_un_brouillon_rien_a_versionner(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'porteur_id' => $this->auteur->getKey()]);
        $source = Devis::factory()->for($piste)->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'brouillon',
            'created_by' => $this->auteur->getKey(),
        ]);

        $this->expectException(ConflitDonnees::class);

        try {
            (new VersionDevis)->creer($source, $this->auteur);
        } catch (ConflitDonnees $exception) {
            $this->assertSame('devis_non_modifiable', $exception->codeMetier);

            throw $exception;
        }
    }

    /**
     * FIX-L4-11 — second chemin identifie : Modules\Core\Services\
     * TransitionStatutDevis (gardien, TRANSITIONS) interdit accepte ->
     * remplace, mais Modules\Suivi\Services\VersionDevis::garantirVersionnable()
     * ne verifiait que 'remplace' et 'brouillon'/'en_validation' — un devis
     * deja ACCEPTE par un client pouvait etre marque « remplace » sans
     * passer par le gardien. La bascule doit desormais le consulter.
     */
    public function test_creer_refuse_une_source_deja_acceptee_et_ne_change_pas_son_statut(): void
    {
        $source = $this->devisFige('accepte');

        try {
            (new VersionDevis)->creer($source, $this->auteur);
            $this->fail('ConflitDonnees attendue : accepte -> remplace est interdit par TransitionStatutDevis.');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('devis_non_modifiable', $exception->codeMetier);
        }

        $source->refresh();
        $this->assertSame('accepte', $source->statut);
    }

    public function test_creer_refuse_une_source_deja_refusee_et_ne_change_pas_son_statut(): void
    {
        $source = $this->devisFige('refuse');

        try {
            (new VersionDevis)->creer($source, $this->auteur);
            $this->fail('ConflitDonnees attendue : refuse -> remplace est interdit par TransitionStatutDevis.');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('devis_non_modifiable', $exception->codeMetier);
        }

        $source->refresh();
        $this->assertSame('refuse', $source->statut);
    }

    public function test_creer_refuse_une_source_expiree_et_ne_change_pas_son_statut(): void
    {
        $source = $this->devisFige('expire');

        try {
            (new VersionDevis)->creer($source, $this->auteur);
            $this->fail('ConflitDonnees attendue : expire -> remplace est interdit par TransitionStatutDevis.');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('devis_non_modifiable', $exception->codeMetier);
        }

        $source->refresh();
        $this->assertSame('expire', $source->statut);
    }
}
