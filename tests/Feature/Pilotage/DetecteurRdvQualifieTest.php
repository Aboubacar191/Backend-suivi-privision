<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Services\DetecteurRdvQualifie;
use Tests\TestCase;

/**
 * RG-P12 — docs/calculs.md § 3, docs/tests.md § 1. RDV qualifie = activite
 * dont le type porte `compte_rdv` ET dont la date est posterieure a
 * l'emission du PREMIER devis de la piste. Aucune saisie n'est demandee au
 * commercial : la detection est DEDUITE.
 */
class DetecteurRdvQualifieTest extends TestCase
{
    use RefreshDatabase;

    private DetecteurRdvQualifie $service;

    private Filiale $filiale;

    private Tiers $tiers;

    private Utilisateur $utilisateur;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new DetecteurRdvQualifie;

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->id]);
        $this->tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->id]);
    }

    public function test_type_sans_compte_rdv_rend_faux(): void
    {
        $piste = $this->creerPiste();
        $this->creerDevisEmis($piste, '2026-01-10');
        $type = $this->creerType(compteRdv: false);
        $activite = $this->creerActivite($piste, $type, '2026-01-15 10:00:00');

        $this->assertFalse($this->service->estRdvQualifie($activite));
    }

    public function test_piste_sans_devis_emis_rend_faux(): void
    {
        $piste = $this->creerPiste();
        $type = $this->creerType(compteRdv: true);
        $activite = $this->creerActivite($piste, $type, '2026-01-15 10:00:00');

        $this->assertFalse($this->service->estRdvQualifie($activite));
    }

    public function test_activite_avant_lemission_du_premier_devis_rend_faux(): void
    {
        $piste = $this->creerPiste();
        $this->creerDevisEmis($piste, '2026-02-01');
        $type = $this->creerType(compteRdv: true);
        $activite = $this->creerActivite($piste, $type, '2026-01-15 10:00:00');

        $this->assertFalse($this->service->estRdvQualifie($activite));
    }

    public function test_activite_apres_lemission_du_premier_devis_rend_vrai(): void
    {
        $piste = $this->creerPiste();
        $this->creerDevisEmis($piste, '2026-01-01');
        $type = $this->creerType(compteRdv: true);
        $activite = $this->creerActivite($piste, $type, '2026-02-15 10:00:00');

        $this->assertTrue($this->service->estRdvQualifie($activite));
    }

    public function test_compare_a_lemission_du_premier_devis_jamais_du_dernier(): void
    {
        $piste = $this->creerPiste();
        // Premier devis emis le 2026-01-01 ; un second, plus recent, le
        // 2026-03-01. RG-P12 compare au PREMIER, pas au dernier.
        $this->creerDevisEmis($piste, '2026-01-01', version: 1);
        $this->creerDevisEmis($piste, '2026-03-01', version: 2);
        $type = $this->creerType(compteRdv: true);

        // Posterieure au premier (01-01) mais anterieure au second (03-01) :
        // qualifie quand meme, la reference est le PREMIER devis emis.
        $activite = $this->creerActivite($piste, $type, '2026-02-01 10:00:00');

        $this->assertTrue($this->service->estRdvQualifie($activite));
    }

    public function test_activite_sans_piste_rend_faux(): void
    {
        $type = $this->creerType(compteRdv: true);
        $activite = Activite::factory()->create([
            'filiale_id' => $this->filiale->id,
            'tiers_id' => $this->tiers->id,
            'type_activite_id' => $type->id,
            'piste_id' => null,
            'auteur_id' => $this->utilisateur->id,
            'date_heure' => '2026-02-15 10:00:00',
        ]);

        $this->assertFalse($this->service->estRdvQualifie($activite));
    }

    public function test_devis_brouillon_sans_date_emission_est_ignore(): void
    {
        $piste = $this->creerPiste();
        Devis::factory()->create([
            'filiale_id' => $this->filiale->id,
            'piste_id' => $piste->id,
            'statut' => 'brouillon',
            'date_emission' => null,
        ]);
        $type = $this->creerType(compteRdv: true);
        $activite = $this->creerActivite($piste, $type, '2026-02-15 10:00:00');

        $this->assertFalse($this->service->estRdvQualifie($activite));
    }

    private function creerPiste(): Piste
    {
        return Piste::factory()->create([
            'filiale_id' => $this->filiale->id,
            'tiers_id' => $this->tiers->id,
        ]);
    }

    private function creerType(bool $compteRdv): TypeActivite
    {
        return TypeActivite::factory()->create([
            'filiale_id' => $this->filiale->id,
            'compte_rdv' => $compteRdv,
        ]);
    }

    private function creerActivite(Piste $piste, TypeActivite $type, string $dateHeure): Activite
    {
        return Activite::factory()->create([
            'filiale_id' => $this->filiale->id,
            'piste_id' => $piste->id,
            'tiers_id' => $this->tiers->id,
            'type_activite_id' => $type->id,
            'auteur_id' => $this->utilisateur->id,
            'date_heure' => $dateHeure,
        ]);
    }

    private function creerDevisEmis(Piste $piste, string $dateEmission, int $version = 1): Devis
    {
        return Devis::factory()->create([
            'filiale_id' => $this->filiale->id,
            'piste_id' => $piste->id,
            'statut' => 'emis',
            'version' => $version,
            'date_emission' => $dateEmission,
        ]);
    }
}
