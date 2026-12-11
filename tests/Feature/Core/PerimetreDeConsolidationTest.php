<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\PerimetreDeConsolidation;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L7-ADDENDUM, ADR-L7-11, standards.perimetre_de_consolidation —
 * Modules\Core\Services\PerimetreDeConsolidation::resoudre().
 *
 * T3 de preuve_par_inversion — LE VRAI TEMOIN, cf. ADR-L1-11 (defaut MESURE
 * en L1 : total=7 au lieu de 2). Compte cumulant admin_groupe ET
 * dirigeant_groupe, perimetre_supervision = [A] SEULE, module actif sur A,
 * B et C. DEUX INVARIANTS INDEPENDANTS, testes ICI dans leur etat CORRECT
 * (le code des deux inversions n'est jamais commite ; leur sortie reelle,
 * observee AVANT correction, est consignee dans le rapport de mission) :
 *   (a) resoudre() lit perimetreDeSupervision(), PAS filialesAutorisees() —
 *       sinon [A, B, C] au lieu de [A] ;
 *   (b) le whereIn EXPLICITE sur core_filiale sert reellement a quelque
 *       chose : le Global Scope SEUL (core_filiale est ::Structure) rend
 *       les TROIS filiales pour ce compte cumule (filialesAutorisees()
 *       vaut TOUT le groupe via admin_groupe), et seul le whereIn EXPLICITE
 *       le retreint au perimetre effectif reel.
 */
class PerimetreDeConsolidationTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    public function test_t3_compte_cumule_ne_resout_que_ce_quil_supervise(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        $filialeC = Filiale::factory()->for($groupe)->create();

        foreach ([$filialeA, $filialeB, $filialeC] as $filiale) {
            ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);
        }

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $cumule = Utilisateur::factory()->compteGroupe()->create();
        $cumule->assignRole(['admin_groupe', 'dirigeant_groupe']);

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $cumule->getKey(),
            'filiale_id' => $filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        Auth::login($cumule);

        /** @var PerimetreDeConsolidation $service */
        $service = $this->app->make(PerimetreDeConsolidation::class);
        $perimetre = $service->resoudre($cumule, 'suivi');

        // (a) — perimetreDeSupervision(), PAS filialesAutorisees().
        $this->assertSame(
            [$filialeA->getKey()],
            $perimetre,
            'PerimetreDeConsolidation doit rendre [A] seule. [A, B, C] signalerait une lecture de filialesAutorisees() (ADR-L1-11).'
        );

        // CONTRASTE (fait partie de l'assertion, ADR-L7-11 T3) : ce MEME
        // compte voit les TROIS filiales sur le Global Scope de structure
        // (filialesAutorisees() inchangee, US-12) — la consolidation, elle,
        // ne doit PAS en profiter.
        $sansWhereInExplicite = Filiale::query()->get();
        $this->assertCount(
            3,
            $sansWhereInExplicite,
            'Sans whereIn explicite, le Global Scope de core_filiale (::Structure -> filialesAutorisees()) rend les TROIS filiales pour ce compte cumule : c\'est precisement ce que le whereIn explicite doit corriger sur les agregats de consolidation.'
        );

        // (b) — le whereIn EXPLICITE, applique au perimetre EFFECTIF resolu
        // par (a), retreint correctement a UNE SEULE filiale.
        $avecWhereInExplicite = Filiale::query()->whereIn('id', $perimetre)->get();
        $this->assertCount(1, $avecWhereInExplicite);
        $this->assertSame($filialeA->getKey(), $avecWhereInExplicite->first()->getKey());

        Auth::logout();
    }

    public function test_perimetre_vide_ne_lit_pas_les_filiales_actives(): void
    {
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        // AUCUNE ligne core_perimetre_supervision.

        Auth::login($dirigeant);

        /** @var PerimetreDeConsolidation $service */
        $service = $this->app->make(PerimetreDeConsolidation::class);

        $this->assertSame([], $service->resoudre($dirigeant, 'suivi'));

        Auth::logout();
    }
}
