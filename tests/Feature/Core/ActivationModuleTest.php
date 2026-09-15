<?php

namespace Tests\Feature\Core;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\ActivationModule;
use Tests\TestCase;

/**
 * US-14, RGL1-02, CA-18, ET-P06 — activation/desactivation d'un module par
 * filiale, et l'invalidation immediate du cache (a ne jamais confondre avec
 * le perimetre, interdit de cache par CA-15).
 */
class ActivationModuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_une_ligne_absente_vaut_inactive(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $this->assertFalse(app(ActivationModule::class)->estActif($filiale->getKey(), 'suivi'));
    }

    public function test_activer_puis_lire_rend_actif(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $auteur = Utilisateur::factory()->compteGroupe()->create();

        app(ActivationModule::class)->activer($filiale, 'pilotage', $auteur);

        $this->assertTrue(app(ActivationModule::class)->estActif($filiale->getKey(), 'pilotage'));
        $this->assertDatabaseHas('core.module_filiale', [
            'filiale_id' => $filiale->getKey(),
            'module' => 'pilotage',
            'actif' => true,
        ]);
        $this->assertDatabaseHas('core.journal_audit', [
            'action' => 'activation_module',
            'utilisateur_id' => $auteur->getKey(),
        ]);
    }

    // Toute ecriture invalide EXPLICITEMENT la cle de cache : l'effet est
    // immediat, les 5 minutes ne sont qu'un filet (jamais une excuse pour un
    // acces perime).
    public function test_la_desactivation_est_immediatement_visible_malgre_le_cache(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $auteur = Utilisateur::factory()->compteGroupe()->create();

        $service = app(ActivationModule::class);
        $service->activer($filiale, 'suivi', $auteur);

        // Peuple le cache (lecture qui memorise pour 5 minutes).
        $this->assertTrue($service->estActif($filiale->getKey(), 'suivi'));

        $service->desactiver($filiale, 'suivi', $auteur);

        $this->assertFalse($service->estActif($filiale->getKey(), 'suivi'));
    }

    public function test_module_core_nest_jamais_active_car_non_documente(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        // 'core' n'est pas une valeur autorisee par la contrainte CHECK
        // chk_module_filiale_module (core.module_filiale ne connait que
        // 'suivi' et 'pilotage' — core n'est pas activable, il est toujours
        // la, CLAUDE.md).
        $this->expectException(QueryException::class);

        DB::statement('INSERT INTO core.module_filiale (filiale_id, module, actif) VALUES (?, ?, ?)', [$filiale->getKey(), 'core', true]);
    }
}
