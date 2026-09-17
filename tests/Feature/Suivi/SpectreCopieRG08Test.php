<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\FonctionDecisionnelle;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\SpectreDecision;
use Modules\Suivi\Models\SpectrePiste;
use Modules\Suivi\Observers\CopieSpectreAlaCreationDePiste;
use Tests\TestCase;

/**
 * ARCHI-L3 § ADR-L3-04 — RG-08 : copie du spectre du tiers vers la piste, A
 * LA CREATION, synchrone (observer), idempotente, sans FK, et AJUSTABLE SANS
 * IMPACT SUR LE TIERS.
 */
class SpectreCopieRG08Test extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Tiers $tiers;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        ModuleFiliale::query()->create(['filiale_id' => $this->filiale->getKey(), 'module' => 'suivi', 'actif' => true]);
    }

    private function creerPiste(): Piste
    {
        $porteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        return Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'porteur_id' => $porteur->getKey(),
        ]);
    }

    public function test_la_creation_dune_piste_copie_le_spectre_du_tiers(): void
    {
        $fonction = FonctionDecisionnelle::factory()->for($this->filiale, 'filiale')->create();
        SpectreDecision::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
            'contact_id' => null,
            'poids' => 3,
        ]);

        $piste = $this->creerPiste();

        $this->assertDatabaseHas('suivi.spectre_piste', [
            'piste_id' => $piste->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
            'poids' => 3,
            'filiale_id' => $this->filiale->getKey(),
        ]);
    }

    public function test_spectre_du_tiers_vide_cree_une_piste_sans_erreur_et_sans_ligne(): void
    {
        $piste = $this->creerPiste();

        $this->assertNotNull($piste->getKey());
        $this->assertSame(0, SpectrePiste::query()->where('piste_id', $piste->getKey())->count());
    }

    public function test_module_suivi_inactif_pour_la_filiale_ne_copie_aucune_ligne(): void
    {
        ModuleFiliale::query()->where('filiale_id', $this->filiale->getKey())->where('module', 'suivi')->update(['actif' => false]);

        $fonction = FonctionDecisionnelle::factory()->for($this->filiale, 'filiale')->create();
        SpectreDecision::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
            'poids' => 3,
        ]);

        $piste = $this->creerPiste();

        $this->assertSame(0, SpectrePiste::query()->where('piste_id', $piste->getKey())->count());
    }

    /**
     * RG-08 — « ajustable sans impact sur le tiers » : modifier le spectre
     * de la PISTE ne touche jamais celui du TIERS, et reciproquement.
     */
    public function test_ajuster_le_spectre_de_la_piste_ne_remonte_pas_sur_le_tiers(): void
    {
        $fonction = FonctionDecisionnelle::factory()->for($this->filiale, 'filiale')->create();
        SpectreDecision::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
            'poids' => 2,
        ]);

        $piste = $this->creerPiste();

        $ligne = SpectrePiste::query()->where('piste_id', $piste->getKey())->firstOrFail();
        $ligne->poids = 4;
        $ligne->save();

        $ligneSourceDuTiers = SpectreDecision::query()->where('tiers_id', $this->tiers->getKey())->firstOrFail();
        $this->assertSame(2, $ligneSourceDuTiers->poids, 'Le spectre du tiers ne doit jamais bouger quand celui de la piste est ajuste.');
    }

    /**
     * IDEMPOTENCE — un rejeu de la copie (observer invoque une seconde fois
     * sur le meme couple piste/tiers) ne double aucun poids, grace aux index
     * uniques partiels.
     */
    public function test_la_copie_est_idempotente_un_rejeu_ne_double_aucun_poids(): void
    {
        $fonction = FonctionDecisionnelle::factory()->for($this->filiale, 'filiale')->create();
        SpectreDecision::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
            'contact_id' => null,
            'poids' => 3,
        ]);

        $piste = $this->creerPiste();

        // Rejoue manuellement l'observer sur la MEME piste : simule un
        // second declenchement (ex. reprise apres echec partiel).
        app(CopieSpectreAlaCreationDePiste::class)->created($piste);

        $this->assertSame(1, SpectrePiste::query()->where('piste_id', $piste->getKey())->count());
        $this->assertDatabaseHas('suivi.spectre_piste', ['piste_id' => $piste->getKey(), 'poids' => 3]);
    }
}
