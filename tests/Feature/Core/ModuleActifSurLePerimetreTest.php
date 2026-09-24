<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Middleware\ModuleActifSurLePerimetre;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Utilisateur;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L7-ADDENDUM, ADR-L7-11 — Modules\Core\Http\Middleware\
 * ModuleActifSurLePerimetre, alias 'module.consolide'. QUATRE BRANCHES,
 * COUVERTURE 100 % LIGNES ET BRANCHES exigee (seuils_qualite.couverture_du_
 * middleware_de_consolidation).
 *
 * T1 et T4 de preuve_par_inversion sont ICI : chaque test documente, dans
 * son corps, l'inversion qui l'a fait echouer AVANT correction — la sortie
 * reelle de chaque inversion est consignee dans le rapport de mission, pas
 * dans ce fichier (le code de l'inversion n'est jamais commite).
 */
class ModuleActifSurLePerimetreTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        Route::middleware(['auth:sanctum', 'module.consolide:suivi'])->get(
            '/test-module-consolide/suivi/ping',
            fn () => response()->noContent()
        );

        Route::middleware(['auth:sanctum', 'module.consolide:pilotage'])->get(
            '/test-module-consolide/pilotage/ping',
            fn () => response()->noContent()
        );
    }

    // BRANCHE 1 (garde defensif) — utilisateur non conforme -> 404.
    // Invocation DIRECTE (pas de chemin HTTP reel : 'auth:sanctum' resout
    // toujours soit une instance d'Utilisateur, soit null, jamais un autre
    // type — c'est pourquoi cette branche est un garde defensif).
    public function test_utilisateur_non_conforme_rend_404(): void
    {
        $middleware = $this->app->make(ModuleActifSurLePerimetre::class);
        $requete = Request::create('/test');

        $reponse = null;

        try {
            $middleware->handle($requete, fn () => response()->noContent(), 'suivi');
            $this->fail('Une exception HTTP 404 etait attendue.');
        } catch (\Throwable $exception) {
            $reponse = $exception;
        }

        $this->assertInstanceOf(NotFoundHttpException::class, $reponse);
    }

    // BRANCHE 2 — perimetre de supervision VIDE -> 404 (ce_que_404_protege_
    // exactement : le filtre ne peut pas verifier l'activation sur un
    // ensemble vide).
    public function test_perimetre_de_supervision_vide_rend_404(): void
    {
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        // AUCUNE ligne core.perimetre_supervision pour ce compte.
        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/test-module-consolide/suivi/ping');

        $reponse->assertStatus(404);
    }

    // BRANCHE 3 — perimetre non vide mais AUCUNE filiale n'a le module actif
    // -> 404. Deux variantes RGL1-02 : ligne 'actif=false' ET ligne ABSENTE.
    public function test_aucune_filiale_active_rend_404_ligne_inactive(): void
    {
        [$dirigeant, $filialeA, $filialeB] = $this->dirigeantAvecPerimetre();

        ModuleFiliale::query()->create(['filiale_id' => $filialeA->getKey(), 'module' => 'suivi', 'actif' => false]);
        ModuleFiliale::query()->create(['filiale_id' => $filialeB->getKey(), 'module' => 'suivi', 'actif' => false]);

        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/test-module-consolide/suivi/ping');

        $reponse->assertStatus(404);
    }

    public function test_aucune_filiale_active_rend_404_ligne_absente(): void
    {
        [$dirigeant] = $this->dirigeantAvecPerimetre();
        // AUCUNE ligne core.module_filiale pour ni A ni B.

        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/test-module-consolide/suivi/ping');

        $reponse->assertStatus(404);
    }

    // BRANCHE 4 — au moins UNE filiale du perimetre a le module actif ->
    // passage (200/204). L'AUTRE filiale du perimetre peut rester inactive :
    // « actif sur AU MOINS UNE filiale suffit » (ADR-L7-11).
    public function test_au_moins_une_filiale_active_laisse_passer(): void
    {
        [$dirigeant, $filialeA, $filialeB] = $this->dirigeantAvecPerimetre();

        ModuleFiliale::query()->create(['filiale_id' => $filialeA->getKey(), 'module' => 'suivi', 'actif' => false]);
        ModuleFiliale::query()->create(['filiale_id' => $filialeB->getKey(), 'module' => 'suivi', 'actif' => true]);

        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/test-module-consolide/suivi/ping');

        $reponse->assertNoContent();
    }

    // CTRL-L7-C, invariant de non-contamination — ce middleware NE LIT
    // JAMAIS filialesAutorisees() : un admin_groupe (filialesAutorisees()
    // vaudrait TOUTES les filiales) sans dirigeant_groupe recoit 404, alors
    // meme que le module est actif sur une filiale du groupe.
    public function test_admin_groupe_sans_dirigeant_groupe_rend_404(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/test-module-consolide/suivi/ping');

        $reponse->assertStatus(404);
    }

    // T1 (preuve_par_inversion) — ORACLE DE LICENCE. Installation « Pilotage
    // seul » simulee (module 'suivi' inactif partout dans le perimetre) :
    // /suivi/... rend 404, /pilotage/... rend 200 sur le MEME compte — ce
    // qui prouve que le 404 vient du module et non du compte.
    public function test_t1_installation_pilocom_seul_suivi_404_pilotage_200(): void
    {
        [$dirigeant, $filialeA, $filialeB] = $this->dirigeantAvecPerimetre();

        ModuleFiliale::query()->create(['filiale_id' => $filialeA->getKey(), 'module' => 'suivi', 'actif' => false]);
        ModuleFiliale::query()->create(['filiale_id' => $filialeB->getKey(), 'module' => 'suivi', 'actif' => false]);
        ModuleFiliale::query()->create(['filiale_id' => $filialeA->getKey(), 'module' => 'pilotage', 'actif' => true]);

        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponseSuivi = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/test-module-consolide/suivi/ping');
        $reponsePilotage = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/test-module-consolide/pilotage/ping');

        // Enveloppe 404 ORDINAIRE (bootstrap/app.php, RGL1-02), pas un code
        // metier distinct qui trahirait l'existence du module.
        $reponseSuivi->assertStatus(404);
        $reponseSuivi->assertJson(['code' => 'RGL1-02']);
        $reponsePilotage->assertNoContent();
    }

    /**
     * T4 (preuve_par_inversion) — PORTEE DU RELACHEMENT. Le meme
     * dirigeant_groupe, perimetre = [A], module actif sur A SEUL, SANS
     * X-Filiale-Id : la route de consolidation (module.consolide) rend 200,
     * ET cinq routes temoins des deux modules (restees sous 'module:<m>')
     * rendent TOUTES 404 sur le MEME appel sans en-tete — le relachement est
     * borne aux deux routes de consolidation, pas au compte.
     */
    public function test_t4_portee_du_relachement_cinq_routes_temoins(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'pilotage', 'actif' => true]);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filiale->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $jeton = $dirigeant->createToken('api')->plainTextToken;
        $client = $this->withHeader('Authorization', 'Bearer '.$jeton);

        // La route de consolidation (mecanisme testable via la vraie route
        // enregistree en L7c) : 200/404 attendu 200 des lors qu'une filiale
        // du perimetre a le module actif.
        $client->getJson('/test-module-consolide/suivi/ping')->assertNoContent();

        // CINQ ROUTES TEMOINS REELLES, DEUX MODULES, TOUTES restees sous
        // 'module:<m>' (mono-filiale) : sans X-Filiale-Id, un dirigeant_
        // groupe y recoit 404 (Modules\Core\Http\Middleware\ModuleActif,
        // INCHANGE), exactement le comportement d'aujourd'hui. Les deux
        // routes nommees par l'addendum (tableaux-de-bord/equipe et
        // /commercial) n'existent pas encore (onze autres operations de L7,
        // HORS PERIMETRE) : remplacees ICI par cinq routes EXISTANTES et
        // EQUIVALENTES du point de vue du filtre 1 (meme middleware, meme
        // groupe), portee au rapport de livraison.
        $client->getJson('/api/v1/suivi/actions')->assertStatus(404);
        $client->getJson('/api/v1/suivi/articles')->assertStatus(404);
        $client->getJson('/api/v1/pilotage/pipeline')->assertStatus(404);
        $client->getJson('/api/v1/pilotage/baremes')->assertStatus(404);
        $client->getJson('/api/v1/pilotage/hypotheses')->assertStatus(404);
    }

    /**
     * @return array{0: Utilisateur, 1: Filiale, 2: Filiale}
     */
    private function dirigeantAvecPerimetre(): array
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        foreach ([$filialeA, $filialeB] as $filiale) {
            PerimetreSupervision::query()->create([
                'utilisateur_id' => $dirigeant->getKey(),
                'filiale_id' => $filiale->getKey(),
                'attribue_par' => $admin->getKey(),
                'attribue_at' => now(),
            ]);
        }

        return [$dirigeant, $filialeA, $filialeB];
    }
}
