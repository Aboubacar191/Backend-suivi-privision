<?php

namespace Tests\Feature\Core\Http;

use Database\Factories\Core\UtilisateurFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L1 POST /auth/connexion — bout en bout, base PostgreSQL reelle.
 * CA-11, CA-12.
 */
class AuthentificationHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    // CA-11 : identifiants corrects -> 200, jeton Sanctum exploitable.
    public function test_ca11_connexion_reussie_rend_un_jeton(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $utilisateur = Utilisateur::factory()->for($filiale, 'filiale')->create(['email' => 'commercial@pilocom.test']);
        $utilisateur->assignRole('commercial');

        $reponse = $this->postJson('/api/v1/auth/connexion', [
            'email' => 'commercial@pilocom.test',
            'mot_de_passe' => UtilisateurFactory::motDePasseClair(),
        ]);

        $reponse->assertOk();
        $reponse->assertJsonStructure(['jeton', 'type', 'expire_at', 'utilisateur' => ['id', 'roles', 'perimetre', 'modules_par_filiale']]);
        $this->assertNotEmpty($reponse->json('jeton'));
        $this->assertSame('Bearer', $reponse->json('type'));

        // Le jeton emis doit fonctionner immediatement sur une route protegee.
        $jeton = $reponse->json('jeton');
        $suite = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/moi');
        $suite->assertOk();
        $suite->assertJsonPath('id', $utilisateur->getKey());
    }

    // CA-11, volet echec : mot de passe errone -> 401, puis verrouillage
    // apres 5 echecs (RGL1-04).
    public function test_ca11_mot_de_passe_errone_rend_401_puis_verrouille_apres_cinq_echecs(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $utilisateur = Utilisateur::factory()->for($filiale, 'filiale')->create(['email' => 'echec@pilocom.test']);
        $utilisateur->assignRole('commercial');

        for ($i = 0; $i < 5; $i++) {
            $reponse = $this->postJson('/api/v1/auth/connexion', [
                'email' => 'echec@pilocom.test',
                'mot_de_passe' => 'Mauvais-Mot-De-Passe-1234!',
            ]);
            $reponse->assertStatus(401);
            $reponse->assertJson(['code' => 'EF-1.3']);
        }

        $sixieme = $this->postJson('/api/v1/auth/connexion', [
            'email' => 'echec@pilocom.test',
            'mot_de_passe' => 'Mauvais-Mot-De-Passe-1234!',
        ]);

        $sixieme->assertStatus(429);
        $sixieme->assertJson(['code' => 'RGL1-04']);
        $sixieme->assertHeader('Retry-After');
    }

    // CA-12 : compte inactif, identifiants corrects -> aucun jeton.
    public function test_ca12_compte_inactif_ne_recoit_aucun_jeton(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $utilisateur = Utilisateur::factory()->inactif()->for($filiale, 'filiale')->create(['email' => 'inactif@pilocom.test']);
        $utilisateur->assignRole('commercial');

        $reponse = $this->postJson('/api/v1/auth/connexion', [
            'email' => 'inactif@pilocom.test',
            'mot_de_passe' => UtilisateurFactory::motDePasseClair(),
        ]);

        $reponse->assertStatus(401);
        $this->assertSame(0, $utilisateur->tokens()->count());
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    protected function tearDown(): void
    {
        RateLimiter::clear('connexion:compte:'.sha1('echec@pilocom.test'));

        parent::tearDown();
    }
}
