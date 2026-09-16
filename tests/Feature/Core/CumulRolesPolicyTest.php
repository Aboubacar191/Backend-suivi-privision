<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\OrigineContact;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\EquipePolicy;
use Modules\Core\Policies\ModuleFilialePolicy;
use Modules\Core\Policies\ReferentielPolicy;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * BUG-L1-14 (docs/dette-bugs.md) — un `return` anticipe dans la branche
 * mono-filiale (commercial|responsable_commercial|dg_filiale) empechait un
 * utilisateur cumulant ce role ET dirigeant_groupe d'atteindre la branche
 * qui l'aurait accepte pour une filiale hors de sa propre filiale mais dans
 * son perimetre de supervision : ajouter un role RETIRAIT un acces.
 *
 * Preuve unique, un seul scenario reproduit sur les trois Policies
 * concernees : dg_filiale(A) + dirigeant_groupe(supervise B) DOIT voir une
 * ressource de la filiale B, exactement comme un dirigeant_groupe seul le
 * verrait.
 */
class CumulRolesPolicyTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Utilisateur $cumule;

    private Filiale $filialeA;

    private Filiale $filialeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($groupe)->create();
        $this->filialeB = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        // dg_filiale sur A : $utilisateur->filiale_id = A.
        $this->cumule = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $this->cumule->assignRole(['dg_filiale', 'dirigeant_groupe']);

        // dirigeant_groupe : supervise B (et seulement B), pas A.
        PerimetreSupervision::query()->create([
            'utilisateur_id' => $this->cumule->getKey(),
            'filiale_id' => $this->filialeB->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);
    }

    public function test_cumul_dg_filiale_et_dirigeant_groupe_voit_module_filiale_de_la_filiale_supervisee(): void
    {
        $module = ModuleFiliale::query()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'module' => 'suivi',
            'actif' => true,
        ]);

        $this->assertTrue(
            (new ModuleFilialePolicy)->view($this->cumule, $module),
            'dg_filiale(A) + dirigeant_groupe(supervise B) doit voir le module de B.'
        );
    }

    public function test_cumul_dg_filiale_et_dirigeant_groupe_voit_equipe_de_la_filiale_supervisee(): void
    {
        $equipe = Equipe::factory()->for($this->filialeB, 'filiale')->create();

        $this->assertTrue(
            (new EquipePolicy)->view($this->cumule, $equipe),
            'dg_filiale(A) + dirigeant_groupe(supervise B) doit voir l\'equipe de B.'
        );
    }

    public function test_cumul_dg_filiale_et_dirigeant_groupe_voit_referentiel_de_la_filiale_supervisee(): void
    {
        $origine = OrigineContact::factory()->for($this->filialeB, 'filiale')->create();

        $this->assertTrue(
            (new ReferentielPolicy)->view($this->cumule, $origine),
            'dg_filiale(A) + dirigeant_groupe(supervise B) doit voir le referentiel de B.'
        );
    }
}
