<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * BUG-L1-07 (QA-L1) — ARCHI-L1 § modele_donnees « core_filiale » (contrat
 * gele) annonce un scope explicite Filiale::visiblesPar() ; il etait absent
 * du modele livre (BadMethodCallException garantie au premier appel).
 */
class FilialeVisiblesParTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    public function test_admin_groupe_voit_toutes_les_filiales(): void
    {
        $groupe = Groupe::factory()->create();
        Filiale::factory()->for($groupe)->count(3)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $this->assertSame(3, Filiale::visiblesPar($admin)->count());
    }

    public function test_dg_filiale_ne_voit_que_sa_propre_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        Filiale::factory()->for($groupe)->create();

        $dg = Utilisateur::factory()->for($filialeA, 'filiale')->create();
        $dg->assignRole('dg_filiale');

        $resultat = Filiale::visiblesPar($dg)->pluck('id')->all();

        $this->assertSame([$filialeA->getKey()], $resultat);
    }
}
