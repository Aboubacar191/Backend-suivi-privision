<?php

namespace Tests\Feature\Core\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\ServiceDevis;
use Tests\TestCase;

/**
 * ARCHI-L4-ADDENDUM § conventions.strategie_tests (test_nouveau_1), adr[0]
 * ADR-L4-09 — RG-14, RG-33. creerVersion() est appelee DIRECTEMENT, sans
 * passer par Modules\Suivi\Services\VersionDevis : elle prouve que la
 * capacite de versionner un devis vit dans core SEUL, independamment du
 * module suivi (mode « Pilocom seul », docs/architecture.md ligne 75,
 * EF-P1.5/P1.6, AMB-L2-05).
 */
class ServiceDevisCreerVersionTest extends TestCase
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

    private function devisSource(): Devis
    {
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'porteur_id' => $this->auteur->getKey(),
        ]);

        return Devis::factory()->for($piste)->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'valide',
            'numero' => 'ABJ-DEV-2026-0007',
            'created_by' => $this->auteur->getKey(),
            'total_ht' => 100_000,
            'total_tva' => 18_000,
            'total_ttc' => 118_000,
            'remise_globale' => '5.00',
        ]);
    }

    public function test_creer_version_nait_en_brouillon_sans_numero_pdf_ni_dates_et_copie_les_totaux(): void
    {
        $source = $this->devisSource();

        $version = app(ServiceDevis::class)->creerVersion($source, $this->auteur);

        $this->assertNotSame($source->getKey(), $version->getKey());
        $this->assertSame('brouillon', $version->statut);
        $this->assertNull($version->numero);
        $this->assertNull($version->pdf_path);
        $this->assertNull($version->date_emission);
        $this->assertNull($version->date_acceptation);
        $this->assertSame($source->getKey(), $version->parent_id);
        $this->assertSame(2, $version->version);
        $this->assertSame($source->filiale_id, $version->filiale_id);
        $this->assertSame($source->piste_id, $version->piste_id);
        $this->assertSame(100_000, $version->total_ht);
        $this->assertSame('5.00', (string) $version->remise_globale);
        $this->assertSame($this->auteur->getKey(), $version->created_by);
        $this->assertSame($this->auteur->getKey(), $version->updated_by);
    }

    public function test_creer_version_bascule_la_source_au_statut_remplace(): void
    {
        $source = $this->devisSource();

        app(ServiceDevis::class)->creerVersion($source, $this->auteur);

        $source->refresh();
        $this->assertSame('remplace', $source->statut);
        $this->assertSame($this->auteur->getKey(), $source->updated_by);
    }
}
