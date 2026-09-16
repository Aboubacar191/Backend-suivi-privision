<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L1-ADDENDUM, ADR-L1-11 point (3), conventions.strategie_tests
 * .test_de_narrowing — « X-Filiale-Id = A pour un compte cumule dont le
 * perimetre de supervision vaut [A, B] : APRES le retrecissement du
 * contexte, les TROIS ensembles valent [A] ou un sous-ensemble de [A]. Un
 * ensemble qui resterait large apres le retrecissement serait une fuite
 * d'exactement la meme famille que celle arbitree ici. »
 *
 * restreindreFilialesAutoriseesA() force la resolution des TROIS ensembles
 * AVANT de les intersecter (piege documente sur la methode) : ce test
 * verifie explicitement que perimetreCommercial(), jamais appelee avant le
 * retrecissement, ne repart PAS large au premier appel qui la resoudrait
 * APRES coup.
 */
class RestreindreFilialesAutoriseesATest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    public function test_les_trois_ensembles_sont_restreints_apres_narrowing(): void
    {
        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        // Une troisieme filiale, hors du perimetre de supervision, pour
        // prouver que filialesAutorisees() (large : admin_groupe -> toutes)
        // se retrecit bien elle aussi.
        Filiale::factory()->for($groupe)->create();

        $cumul = Utilisateur::factory()->compteGroupe()->create();
        $cumul->assignRole(['admin_groupe', 'dirigeant_groupe']);
        $attributeur = Utilisateur::factory()->compteGroupe()->create();

        foreach ([$filialeA, $filialeB] as $filiale) {
            PerimetreSupervision::query()->create([
                'utilisateur_id' => $cumul->getKey(),
                'filiale_id' => $filiale->getKey(),
                'attribue_par' => $attributeur->getKey(),
                'attribue_at' => now(),
            ]);
        }

        // AVANT narrowing : les trois ensembles sont larges, chacun a sa
        // maniere (invariant de non-contamination : ils restent DIFFERENTS
        // les uns des autres tant qu'aucun retrecissement n'a eu lieu).
        $this->assertCount(3, $cumul->filialesAutorisees(), 'admin_groupe verse TOUTES les filiales au perimetre de structure.');
        $this->assertEqualsCanonicalizing([$filialeA->getKey(), $filialeB->getKey()], $cumul->perimetreDeSupervision());
        // perimetreCommercial() n'est PAS encore resolue a ce stade : c'est
        // volontaire, pour prouver que restreindreFilialesAutoriseesA() la
        // force AVANT de retrecir (sinon elle repartirait large une fois
        // resolue APRES coup).

        $cumul->restreindreFilialesAutoriseesA($filialeA->getKey());

        $this->assertSame([$filialeA->getKey()], $cumul->filialesAutorisees());
        $this->assertSame([$filialeA->getKey()], $cumul->perimetreDeSupervision());
        $this->assertSame([$filialeA->getKey()], $cumul->perimetreCommercial());
    }
}
