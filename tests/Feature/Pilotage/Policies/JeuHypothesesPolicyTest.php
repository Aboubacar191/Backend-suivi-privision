<?php

namespace Tests\Feature\Pilotage\Policies;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\RepartitionCommercial;
use Modules\Pilotage\Policies\JeuHypothesesPolicy;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ADR-L6-09 — CINQ methodes, et pas une de plus : view, create, update,
 * soumettre, valider. Predicats ligne a ligne de la matrice CDC Pilocom § 9.
 */
class JeuHypothesesPolicyTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private JeuHypothesesPolicy $policy;

    private Filiale $filiale;

    private Filiale $autreFiliale;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $this->policy = new JeuHypothesesPolicy;

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->autreFiliale = Filiale::factory()->for($groupe)->create();
    }

    public function test_un_commercial_sans_part_dans_la_repartition_ne_voit_pas_le_jeu(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $commercial->assignRole('commercial');

        $jeu = JeuHypotheses::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $jeu->load('repartitionCommercial');

        $this->assertFalse($this->policy->view($commercial, $jeu));
    }

    public function test_un_commercial_avec_une_part_dans_la_repartition_voit_le_jeu(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $commercial->assignRole('commercial');

        $jeu = JeuHypotheses::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        RepartitionCommercial::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'jeu_id' => $jeu->getKey(),
            'utilisateur_id' => $commercial->getKey(),
            'part' => '1.0000',
        ]);
        $jeu->load('repartitionCommercial');

        $this->assertTrue($this->policy->view($commercial, $jeu));
    }

    public function test_un_responsable_commercial_voit_le_jeu_de_sa_filiale(): void
    {
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $jeu = JeuHypotheses::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $this->assertTrue($this->policy->view($responsable, $jeu));
    }

    public function test_un_responsable_commercial_ne_voit_pas_le_jeu_dune_autre_filiale(): void
    {
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $jeu = JeuHypotheses::factory()->create(['filiale_id' => $this->autreFiliale->getKey()]);

        $this->assertFalse($this->policy->view($responsable, $jeu));
    }

    public function test_seul_le_responsable_commercial_peut_creer(): void
    {
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $dgFiliale = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $dgFiliale->assignRole('dg_filiale');

        $this->assertTrue($this->policy->create($responsable));
        $this->assertFalse($this->policy->create($dgFiliale));
    }

    public function test_le_dg_filiale_ne_peut_ni_creer_ni_modifier(): void
    {
        $dgFiliale = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $dgFiliale->assignRole('dg_filiale');

        $jeu = JeuHypotheses::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $this->assertFalse($this->policy->create($dgFiliale));
        $this->assertFalse($this->policy->update($dgFiliale, $jeu));
    }

    public function test_seul_le_responsable_commercial_peut_soumettre(): void
    {
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $dgFiliale = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $dgFiliale->assignRole('dg_filiale');

        $jeu = JeuHypotheses::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $this->assertTrue($this->policy->soumettre($responsable, $jeu));
        $this->assertFalse($this->policy->soumettre($dgFiliale, $jeu));
    }

    public function test_un_responsable_commercial_ne_peut_pas_soumettre_le_jeu_dune_autre_filiale(): void
    {
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $jeu = JeuHypotheses::factory()->create(['filiale_id' => $this->autreFiliale->getKey()]);

        $this->assertFalse($this->policy->soumettre($responsable, $jeu));
    }

    public function test_seul_le_dg_filiale_peut_valider(): void
    {
        $dgFiliale = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $dgFiliale->assignRole('dg_filiale');

        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $dirigeantGroupe = Utilisateur::factory()->compteGroupe()->create();
        $dirigeantGroupe->assignRole('dirigeant_groupe');

        $jeu = JeuHypotheses::factory()->enValidation()->create(['filiale_id' => $this->filiale->getKey()]);

        $this->assertTrue($this->policy->valider($dgFiliale, $jeu));
        $this->assertFalse($this->policy->valider($responsable, $jeu));
        $this->assertFalse($this->policy->valider($dirigeantGroupe, $jeu));
    }

    public function test_un_dirigeant_groupe_ne_peut_ni_creer_ni_modifier_ni_valider_meme_dans_son_perimetre(): void
    {
        // RG-P01, RG-06 : le dirigeant groupe est en LECTURE SEULE.
        $dirigeantGroupe = Utilisateur::factory()->compteGroupe()->create();
        $dirigeantGroupe->assignRole('dirigeant_groupe');

        $jeu = JeuHypotheses::factory()->enValidation()->create(['filiale_id' => $this->filiale->getKey()]);

        $this->assertFalse($this->policy->create($dirigeantGroupe));
        $this->assertFalse($this->policy->update($dirigeantGroupe, $jeu));
        $this->assertFalse($this->policy->valider($dirigeantGroupe, $jeu));
    }
}
