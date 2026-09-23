<?php

namespace Tests\Feature\Suivi\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ParametreFiliale as ParametreFilialeModele;
use Modules\Suivi\Services\ParametreFiliale;
use Tests\TestCase;

/**
 * ARCHI-L4 § ADR-L4-04 — RG-31 : les deux seuils n'ont AUCUN defaut, leur
 * absence LEVE, elle ne suppose JAMAIS un seuil.
 */
class ParametreFilialeTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    protected function setUp(): void
    {
        parent::setUp();

        $this->filiale = Filiale::factory()->for(Groupe::factory())->create();
    }

    public function test_seuil_absent_leve_une_exception_metier_409(): void
    {
        $this->expectException(ConflitDonnees::class);

        try {
            (new ParametreFiliale)->seuilsValidationDevis($this->filiale->getKey());
        } catch (ConflitDonnees $exception) {
            $this->assertSame('seuil_validation_devis_absent', $exception->codeMetier);

            throw $exception;
        }
    }

    public function test_un_seul_des_deux_seuils_configure_leve_aussi(): void
    {
        ParametreFilialeModele::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'seuil_validation_devis_niveau_1',
            'valeur' => '5000000',
            'type' => 'montant',
            'module' => 'suivi',
        ]);

        $this->expectException(ConflitDonnees::class);

        try {
            (new ParametreFiliale)->seuilsValidationDevis($this->filiale->getKey());
        } catch (ConflitDonnees $exception) {
            $this->assertSame('seuil_validation_devis_absent', $exception->codeMetier);

            throw $exception;
        }
    }

    public function test_seuils_incoherents_niveau_2_inferieur_ou_egal_au_niveau_1(): void
    {
        $this->creerSeuils($this->filiale->getKey(), niveau1: 10_000_000, niveau2: 10_000_000);

        $this->expectException(ConflitDonnees::class);

        try {
            (new ParametreFiliale)->seuilsValidationDevis($this->filiale->getKey());
        } catch (ConflitDonnees $exception) {
            $this->assertSame('seuils_validation_incoherents', $exception->codeMetier);

            throw $exception;
        }
    }

    public function test_deux_seuils_coherents_sont_rendus_en_entiers(): void
    {
        $this->creerSeuils($this->filiale->getKey(), niveau1: 5_000_000, niveau2: 20_000_000);

        $seuils = (new ParametreFiliale)->seuilsValidationDevis($this->filiale->getKey());

        $this->assertSame(['niveau_1' => 5_000_000, 'niveau_2' => 20_000_000], $seuils);
    }

    /**
     * MISSION BACKEND-L4b — EF-11.2 : contrairement aux deux seuils de
     * RG-31, cette cle a un DEFAUT documente ('1', autorisees).
     */
    public function test_lignes_libres_autorisees_absente_rend_true_par_defaut(): void
    {
        $this->assertTrue((new ParametreFiliale)->lignesLibresAutorisees($this->filiale->getKey()));
    }

    public function test_lignes_libres_autorisees_configuree_a_zero_rend_false(): void
    {
        ParametreFilialeModele::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'lignes_libres_autorisees',
            'valeur' => '0',
            'type' => 'booleen',
            'module' => 'suivi',
        ]);

        $this->assertFalse((new ParametreFiliale)->lignesLibresAutorisees($this->filiale->getKey()));
    }

    public function test_lignes_libres_autorisees_configuree_a_un_rend_true(): void
    {
        ParametreFilialeModele::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'lignes_libres_autorisees',
            'valeur' => '1',
            'type' => 'booleen',
            'module' => 'suivi',
        ]);

        $this->assertTrue((new ParametreFiliale)->lignesLibresAutorisees($this->filiale->getKey()));
    }

    private function creerSeuils(int $filialeId, int $niveau1, int $niveau2): void
    {
        ParametreFilialeModele::query()->create([
            'filiale_id' => $filialeId,
            'cle' => 'seuil_validation_devis_niveau_1',
            'valeur' => (string) $niveau1,
            'type' => 'montant',
            'module' => 'suivi',
        ]);

        ParametreFilialeModele::query()->create([
            'filiale_id' => $filialeId,
            'cle' => 'seuil_validation_devis_niveau_2',
            'valeur' => (string) $niveau2,
            'type' => 'montant',
            'module' => 'suivi',
        ]);
    }
}
