<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L1 X-Filiale-Id et perimetre de supervision — CA-14, CA-15, CA-16,
 * CA-17, bout en bout, base PostgreSQL reelle, via de VRAIES routes
 * /api/v1/filiales et /api/v1/utilisateurs/{id}/perimetre.
 */
class PerimetreHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    // CA-14, CA-17 : un dirigeant groupe dont le perimetre couvre la
    // filiale A mais pas B recoit 403 en desigant B via X-Filiale-Id, et le
    // refus est journalise avec l'IP (RGL1-03).
    public function test_ca14_ca17_filiale_hors_perimetre_via_en_tete_renvoie_403_et_journalise(): void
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
            ->withHeader('X-Filiale-Id', (string) $filialeB->getKey())
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.42'])
            ->getJson('/api/v1/filiales');

        $reponse->assertStatus(403);
        $reponse->assertJson(['code' => 'RG-06']);

        $this->assertDatabaseHas('core_journal_audit', [
            'utilisateur_id' => $dirigeant->getKey(),
            'action' => 'refus_perimetre',
            'ip' => '203.0.113.42',
        ]);
    }

    // CA-16 : un utilisateur mono-filiale envoie X-Filiale-Id vers une autre
    // filiale -> ignore, la reponse reste limitee a sa propre filiale.
    public function test_ca16_en_tete_ignore_pour_role_mono_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $commercial = Utilisateur::factory()->for($filialeA, 'filiale')->create();
        $commercial->assignRole('commercial');
        $jeton = $commercial->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->withHeader('X-Filiale-Id', (string) $filialeB->getKey())
            ->getJson('/api/v1/filiales');

        $reponse->assertOk();
        $ids = collect((array) $reponse->json('data'))->pluck('id')->all();
        $this->assertSame([$filialeA->getKey()], $ids);
    }

    /**
     * CA-15 — methodologie IMPOSEE : jeton Sanctum REEL et
     * Auth::forgetGuards() entre les deux requetes (jamais actingAs(), qui
     * figerait la meme instance PHP et masquerait la coupure derriere la
     * memoisation d'ADR-L1-03).
     *
     * Le retrait passe par la VRAIE route PUT /utilisateurs/{id}/perimetre
     * (pas une manipulation directe de la base) : c'est le chemin par
     * lequel un administrateur retire reellement une filiale.
     */
    public function test_ca15_retrait_dune_filiale_coupe_lacces_des_la_requete_suivante(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jetonAdmin = $admin->createToken('api')->plainTextToken;

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $jetonDirigeant = $dirigeant->createToken('api')->plainTextToken;

        // 1) Premiere requete : le dirigeant voit la filiale A.
        $premiere = $this->withHeader('Authorization', 'Bearer '.$jetonDirigeant)->getJson('/api/v1/filiales');
        $premiere->assertOk();
        $this->assertContains($filialeA->getKey(), collect((array) $premiere->json('data'))->pluck('id')->all());

        Auth::forgetGuards();

        // 2) L'administrateur retire la filiale A du perimetre via la
        // vraie route (tableau vide : perimetre remplace, pas complete).
        $retrait = $this->withHeader('Authorization', 'Bearer '.$jetonAdmin)
            ->putJson('/api/v1/utilisateurs/'.$dirigeant->getKey().'/perimetre', ['filiales' => []]);
        $retrait->assertOk();
        $retrait->assertJsonPath('filiales', []);

        Auth::forgetGuards();

        // 3) MEME jeton dirigeant, requete suivante : l'acces est coupe
        // IMMEDIATEMENT, sans reconnexion.
        $seconde = $this->withHeader('Authorization', 'Bearer '.$jetonDirigeant)->getJson('/api/v1/filiales');
        $seconde->assertOk();
        $this->assertSame([], $seconde->json('data'));
    }

    // GET /utilisateurs/{id}/perimetre : dirigeant_groupe lit LE SIEN, 403
    // sur celui d'un autre dirigeant (RG-06).
    public function test_dirigeant_groupe_ne_lit_que_son_propre_perimetre(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $dirigeantA = Utilisateur::factory()->compteGroupe()->create();
        $dirigeantA->assignRole('dirigeant_groupe');
        $dirigeantB = Utilisateur::factory()->compteGroupe()->create();
        $dirigeantB->assignRole('dirigeant_groupe');

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeantA->getKey(),
            'filiale_id' => $filiale->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $jetonA = $dirigeantA->createToken('api')->plainTextToken;

        $lireLeSien = $this->withHeader('Authorization', 'Bearer '.$jetonA)
            ->getJson('/api/v1/utilisateurs/'.$dirigeantA->getKey().'/perimetre');
        $lireLeSien->assertOk();
        $lireLeSien->assertJsonPath('filiales.0.id', $filiale->getKey());

        $lireUnAutre = $this->withHeader('Authorization', 'Bearer '.$jetonA)
            ->getJson('/api/v1/utilisateurs/'.$dirigeantB->getKey().'/perimetre');
        $lireUnAutre->assertStatus(403);
    }
}
