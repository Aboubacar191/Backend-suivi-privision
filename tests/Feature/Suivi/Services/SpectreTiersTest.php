<?php

namespace Tests\Feature\Suivi\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\FonctionDecisionnelle;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\SpectreDecision;
use Modules\Suivi\Services\SpectreTiers;
use Tests\TestCase;

/**
 * ARCHI-L3 § conventions.structure_des_services_de_L3 — spectre de
 * REFERENCE du tiers. N'emet JAMAIS d'evenement (contrairement a
 * Suivi\Services\SpectrePiste) : ce spectre n'est celui d'aucune piste.
 */
class SpectreTiersTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Tiers $tiers;

    private FonctionDecisionnelle $fonction;

    private Contact $contact;

    private Utilisateur $auteur;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->fonction = FonctionDecisionnelle::factory()->for($this->filiale, 'filiale')->create();
        $this->contact = Contact::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'fonction_decisionnelle_id' => $this->fonction->getKey(),
        ]);
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    public function test_remplacer_cree_les_lignes_du_spectre_de_reference(): void
    {
        app(SpectreTiers::class)->remplacer($this->tiers, [
            ['fonction_decisionnelle_id' => $this->fonction->getKey(), 'contact_id' => $this->contact->getKey(), 'poids' => 3],
        ], $this->auteur);

        $this->assertDatabaseHas('suivi.spectre_decision', [
            'tiers_id' => $this->tiers->getKey(),
            'poids' => 3,
        ]);
    }

    public function test_remplacer_supprime_physiquement_les_lignes_retirees(): void
    {
        $service = app(SpectreTiers::class);
        $service->remplacer($this->tiers, [
            ['fonction_decisionnelle_id' => $this->fonction->getKey(), 'contact_id' => $this->contact->getKey(), 'poids' => 3],
        ], $this->auteur);

        $service->remplacer($this->tiers, [], $this->auteur);

        $this->assertSame(0, SpectreDecision::query()->where('tiers_id', $this->tiers->getKey())->count());
    }

    public function test_un_poids_hors_bornes_est_refuse(): void
    {
        $this->expectException(DonneeInvalideMetier::class);

        app(SpectreTiers::class)->remplacer($this->tiers, [
            ['fonction_decisionnelle_id' => $this->fonction->getKey(), 'contact_id' => null, 'poids' => 5],
        ], $this->auteur);
    }

    /**
     * 'contact_hors_tiers' — repris tel quel de L2 (ADR-L2-04 point 2) pour
     * le spectre.
     */
    public function test_un_contact_dun_autre_tiers_est_refuse(): void
    {
        $autreTiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $contactDunAutreTiers = Contact::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $autreTiers->getKey(),
            'fonction_decisionnelle_id' => $this->fonction->getKey(),
        ]);

        try {
            app(SpectreTiers::class)->remplacer($this->tiers, [
                ['fonction_decisionnelle_id' => $this->fonction->getKey(), 'contact_id' => $contactDunAutreTiers->getKey(), 'poids' => 2],
            ], $this->auteur);
            $this->fail('DonneeInvalideMetier attendue.');
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('contact_hors_tiers', $exception->codeMetier);
        }
    }
}
