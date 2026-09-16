<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * BUG-L1-01 (QA-L1, iteration 1) — CA-14, RGL1-03, ET-06. Les DEUX chemins
 * qui violaient core.journal_audit.chk_journal_audit_objet (objet_id NULL
 * alors qu'objet_type ne l'etait pas) sont couverts ICI de facon
 * PERMANENTE : un refus de perimetre doit produire, EN BASE, une ligne
 * action='refus_perimetre' portant l'adresse IP — jamais seulement un 403
 * correct avec une trace qui disparait sans bruit.
 *
 * Sur PostgreSQL, un INSERT en erreur avorte la transaction ouverte par
 * RefreshDatabase : chaque cas est donc isole dans son propre test (meme
 * precaution que l'instrumentation QA d'origine).
 */
class JournalAuditRefusPerimetreTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    // Chemin 1 : Modules\Core\Policies\ModuleFilialePolicy::view() — la
    // ModuleFiliale evaluee par la Policy est une instance TEMOIN non
    // persistee (ModuleFilialeController::index()), son getKey() etait donc
    // NULL et faisait echouer l'INSERT du journal.
    public function test_refus_sur_modules_hors_perimetre_est_journalise_avec_ip(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);
        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.42'])
            ->getJson('/api/v1/filiales/'.$filialeB->getKey().'/modules');

        $reponse->assertStatus(403);
        $reponse->assertJsonPath('code', 'RG-06');

        $this->assertDatabaseHas('core.journal_audit', [
            'utilisateur_id' => $dirigeant->getKey(),
            'action' => 'refus_perimetre',
            'ip' => '198.51.100.42',
        ]);
    }

    // Chemin 2 : Modules\Core\Http\Controllers\ReferentielControllerAbstrait
    // ::resoudreFilialeCible() — objet_id=null litteral passe a
    // VerifiePerimetre::dansLePerimetre() faisait echouer l'INSERT.
    public function test_refus_sur_creation_referentiel_hors_perimetre_est_journalise_avec_ip(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $responsable = Utilisateur::factory()->for($filialeA, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.43'])
            ->postJson('/api/v1/referentiels/origines-contact', [
                'libelle' => 'Sonde perimetre', 'filiale_id' => $filialeB->getKey(),
            ]);

        $reponse->assertStatus(403);
        $reponse->assertJsonPath('code', 'RG-06');

        $this->assertDatabaseHas('core.journal_audit', [
            'utilisateur_id' => $responsable->getKey(),
            'action' => 'refus_perimetre',
            'ip' => '198.51.100.43',
        ]);

        // La ligne refusee elle-meme n'a jamais ete creee (aucune fuite
        // d'ecriture croisee entre filiales).
        $this->assertSame(
            0,
            DB::table('core.origine_contact')->where('filiale_id', $filialeB->getKey())->count()
        );
    }
}
