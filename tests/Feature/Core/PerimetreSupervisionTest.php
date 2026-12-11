<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\OrigineContact;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\GestionPerimetre;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * EF-1.4, RG-06, US-13 — CA-14, CA-15. Base PostgreSQL reelle
 * (RefreshDatabase), AUCUNE doublure : les filiales, le perimetre et les
 * referentiels sont des lignes reelles (BUG-10 solde pour ce perimetre).
 *
 * IMPORTANT : l'authentification se fait par un VRAI jeton Sanctum
 * (Authorization: Bearer ...), jamais par actingAs(). actingAs() fige la
 * MEME instance PHP d'Utilisateur sur le garde pour tout le test, ce qui
 * fausserait justement la preuve de CA-15 (ADR-L1-03 : la memoisation est
 * PAR REQUETE HTTP). Un jeton reel force Sanctum a relire
 * core_utilisateur — donc une INSTANCE FRAICHE — a chaque appel HTTP
 * simule, exactement le scenario que CA-15 doit prouver.
 */
class PerimetreSupervisionTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        // Route de test enregistree dans un groupe protege
        // (auth:sanctum -> contexte.filiale), exactement le modele impose
        // par ARCHI-L1 § filtres_cumules.filtre_1_module_actif.test pour les
        // filtres qui n'ont encore aucune route reelle en L1.
        // Pas de groupe 'api' ici (SubstituteBindings n'y tourne pas) : le
        // modele est resolu explicitement, pas par binding implicite.
        Route::middleware(['auth:sanctum', 'contexte.filiale'])->get(
            '/test-perimetre/filiale/{id}',
            function (string $id) {
                $filiale = Filiale::query()->findOrFail((int) $id);

                if (! Gate::allows('view', $filiale)) {
                    abort(403, 'Filiale hors de votre perimetre.');
                }

                return response()->noContent();
            }
        );
    }

    // CA-14 : un dirigeant groupe dont le perimetre couvre A mais pas B
    // recoit 403 sur une ressource de B, journalise avec son IP.
    public function test_dirigeant_groupe_recoit_403_hors_perimetre_et_journalise_avec_ip(): void
    {
        [$dirigeant, $filialeA, $filialeB] = $this->creerDirigeantAvecPerimetre();
        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->getJson('/test-perimetre/filiale/'.$filialeB->getKey());

        $reponse->assertStatus(403);

        $this->assertDatabaseHas('core_journal_audit', [
            'utilisateur_id' => $dirigeant->getKey(),
            'action' => 'refus_perimetre',
            'ip' => '203.0.113.9',
        ]);
    }

    public function test_dirigeant_groupe_accede_a_la_filiale_de_son_perimetre(): void
    {
        [$dirigeant, $filialeA] = $this->creerDirigeantAvecPerimetre();
        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/test-perimetre/filiale/'.$filialeA->getKey());

        $reponse->assertNoContent();
    }

    // CA-15 : retirer une filiale du perimetre coupe l'acces DES LA REQUETE
    // SUIVANTE, sans reconnexion — MEME jeton, deux requetes HTTP distinctes.
    public function test_le_retrait_dune_filiale_coupe_lacces_des_la_requete_suivante(): void
    {
        [$dirigeant, $filialeA] = $this->creerDirigeantAvecPerimetre();
        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $premiere = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/test-perimetre/filiale/'.$filialeA->getKey());
        $premiere->assertNoContent();

        // Retrait PHYSIQUE de la ligne de perimetre (comme le fait
        // GestionPerimetre::remplacer() — SUPPRESSION physique voulue).
        PerimetreSupervision::query()
            ->where('utilisateur_id', $dirigeant->getKey())
            ->where('filiale_id', $filialeA->getKey())
            ->delete();

        // Le harnais de test Laravel NE detruit PAS le conteneur applicatif
        // entre deux appels HTTP simules dans un meme test : le garde
        // 'sanctum' (RequestGuard) garderait sinon en cache l'instance
        // Utilisateur resolue lors du PREMIER appel, ce qu'aucune requete
        // HTTP reelle ne ferait (chaque requete reelle boot une application
        // neuve). forgetGuards() force la RE-resolution du garde — donc une
        // relecture reelle du jeton et de core_utilisateur — pour que la
        // seconde ligne ci-dessous simule fidelement une VRAIE deuxieme
        // requete HTTP independante, seule preuve valable de CA-15.
        Auth::forgetGuards();

        $seconde = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/test-perimetre/filiale/'.$filialeA->getKey());
        $seconde->assertStatus(403);
    }

    // Meme preuve, via le service GestionPerimetre::remplacer() (le vrai
    // chemin d'ecriture, pas une suppression directe).
    public function test_gestionperimetre_remplacer_coupe_lacces_immediatement(): void
    {
        [$dirigeant, $filialeA, $filialeB] = $this->creerDirigeantAvecPerimetre();
        $jeton = $dirigeant->createToken('api')->plainTextToken;
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $premiere = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/test-perimetre/filiale/'.$filialeA->getKey());
        $premiere->assertNoContent();

        app(GestionPerimetre::class)->remplacer($dirigeant, [], $admin, '127.0.0.1');

        Auth::forgetGuards();

        $seconde = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/test-perimetre/filiale/'.$filialeA->getKey());
        $seconde->assertStatus(403);

        $this->assertDatabaseHas('core_journal_audit', [
            'utilisateur_id' => $admin->getKey(),
            'action' => 'modification_perimetre',
            'objet_id' => $dirigeant->getKey(),
        ]);
    }

    // Cas limite n.2 SPEC-L1 : perimetre VIDE, il ne voit rien.
    public function test_dirigeant_groupe_au_perimetre_vide_ne_voit_rien(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        OrigineContact::factory()->for($filiale)->create();

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        $this->actingAs($dirigeant, 'sanctum');

        $this->assertSame(0, OrigineContact::query()->count());
    }

    /**
     * @return array{0: Utilisateur, 1: Filiale, 2: Filiale}
     */
    private function creerDirigeantAvecPerimetre(): array
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        $admin = Utilisateur::factory()->compteGroupe()->create();

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        return [$dirigeant, $filialeA, $filialeB];
    }
}
