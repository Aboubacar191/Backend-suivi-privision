<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L1 GET /moi — CA-13, bout en bout, base PostgreSQL reelle.
 */
class ProfilHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    // CA-13 : profil complet, sans hachage du mot de passe ni jeton.
    public function test_ca13_profil_complet_sans_hachage_ni_jeton(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'pilotage', 'actif' => false]);

        $utilisateur = Utilisateur::factory()->for($filiale, 'filiale')->create([
            'nom' => 'Kone', 'prenom' => 'Awa', 'taux_remise_max' => 12.5,
        ]);
        $utilisateur->assignRole('commercial');
        $jeton = $utilisateur->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/moi');

        $reponse->assertOk();
        $reponse->assertJsonPath('id', $utilisateur->getKey());
        $reponse->assertJsonPath('nom', 'Kone');
        $reponse->assertJsonPath('roles', ['commercial']);
        $reponse->assertJsonPath('actif', true);
        $reponse->assertJsonPath('deux_facteurs', false);
        $reponse->assertJsonPath('filiale.id', $filiale->getKey());
        $reponse->assertJsonPath('perimetre.0.id', $filiale->getKey());
        $reponse->assertJsonPath('modules_par_filiale.0.modules', ['suivi']);

        // CA-13 : jamais de hachage du mot de passe ni de jeton dans la
        // reponse — verifie sur le corps BRUT, pas seulement sur des cles
        // connues (une future colonne sensible ne doit pas passer au
        // travers).
        $corpsBrut = $reponse->getContent();
        $this->assertStringNotContainsString($utilisateur->password, $corpsBrut);
        $this->assertStringNotContainsString('password', $corpsBrut);
        $this->assertStringNotContainsString('"jeton"', $corpsBrut);
    }

    // Cas limite SPEC-L1 n.2 : dirigeant groupe au perimetre vide ne voit rien.
    public function test_dirigeant_groupe_au_perimetre_vide_a_un_profil_sans_filiale(): void
    {
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/moi');

        $reponse->assertOk();
        $reponse->assertJsonPath('perimetre', []);
        $reponse->assertJsonPath('modules_par_filiale', []);
        $reponse->assertJsonPath('filiale', null);
    }

    // Cas limite SPEC-L1 n.7 : cumul de roles, l'union des roles est rendue.
    public function test_profil_dun_compte_a_deux_roles_cumules(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $cumul = Utilisateur::factory()->compteGroupe()->create();
        $cumul->assignRole(['admin_groupe', 'dirigeant_groupe']);
        $attributeur = Utilisateur::factory()->compteGroupe()->create();

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $cumul->getKey(),
            'filiale_id' => $filiale->getKey(),
            'attribue_par' => $attributeur->getKey(),
            'attribue_at' => now(),
        ]);

        $jeton = $cumul->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/moi');

        $reponse->assertOk();
        $roles = $reponse->json('roles');
        sort($roles);
        $this->assertSame(['admin_groupe', 'dirigeant_groupe'], $roles);
    }

    // 401 sans jeton.
    public function test_moi_sans_jeton_renvoie_401(): void
    {
        $reponse = $this->getJson('/api/v1/moi');

        $reponse->assertStatus(401);
    }
}
