<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L1 tag Organisation — POST /equipes, PATCH /equipes/{id}.
 *
 * Decision utilisateur du 21/10/2026 (docs/decisions.md) : dg_filiale peut
 * desormais CREER une equipe dans SA PROPRE filiale et lui affecter un
 * responsable commercial valide. update() et archiver() restent reserves a
 * admin_groupe seul, perimetre strictement borne a create().
 */
class EquipesHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    // Cas de succes : dg_filiale cree une equipe dans sa propre filiale avec
    // un responsable_commercial valide de cette meme filiale.
    public function test_dg_filiale_cree_une_equipe_dans_sa_filiale_avec_un_responsable_commercial_valide(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $dgFiliale = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dgFiliale->assignRole('dg_filiale');
        $jeton = $dgFiliale->createToken('api')->plainTextToken;

        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/equipes', [
            'filiale_id' => $filiale->getKey(),
            'libelle' => 'Equipe Nord',
            'responsable_id' => $responsable->getKey(),
        ]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('libelle', 'Equipe Nord');
        $reponse->assertJsonPath('responsable.id', $responsable->getKey());

        $this->assertDatabaseHas('core_equipe', [
            'filiale_id' => $filiale->getKey(),
            'libelle' => 'Equipe Nord',
            'responsable_id' => $responsable->getKey(),
        ]);
    }

    // Refus : creer une equipe dans une AUTRE filiale que la sienne, jamais
    // de correction silencieuse (filiale_id explicitement differente).
    public function test_dg_filiale_ne_peut_pas_creer_une_equipe_dans_une_autre_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        $dgFiliale = Utilisateur::factory()->for($filialeA, 'filiale')->create();
        $dgFiliale->assignRole('dg_filiale');
        $jeton = $dgFiliale->createToken('api')->plainTextToken;

        $responsable = Utilisateur::factory()->for($filialeB, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/equipes', [
            'filiale_id' => $filialeB->getKey(),
            'libelle' => 'Equipe Sud',
            'responsable_id' => $responsable->getKey(),
        ]);

        $reponse->assertStatus(403);
        $reponse->assertJsonPath('code', 'filiale_hors_perimetre_dg_filiale');
        $this->assertDatabaseMissing('core_equipe', ['libelle' => 'Equipe Sud']);
    }

    // Refus : responsable_id absent, un dg_filiale restreint doit toujours
    // affecter un responsable a la creation.
    public function test_dg_filiale_ne_peut_pas_creer_une_equipe_sans_responsable(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $dgFiliale = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dgFiliale->assignRole('dg_filiale');
        $jeton = $dgFiliale->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/equipes', [
            'filiale_id' => $filiale->getKey(),
            'libelle' => 'Equipe Sans Responsable',
        ]);

        $reponse->assertStatus(422);
        $this->assertArrayHasKey('responsable_id', $reponse->json('errors'));
        $this->assertDatabaseMissing('core_equipe', ['libelle' => 'Equipe Sans Responsable']);
    }

    // Refus : responsable_id fourni mais ne porte pas le role
    // responsable_commercial (ici un simple commercial).
    public function test_dg_filiale_ne_peut_pas_affecter_un_responsable_sans_le_role_attendu(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $dgFiliale = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dgFiliale->assignRole('dg_filiale');
        $jeton = $dgFiliale->createToken('api')->plainTextToken;

        $commercial = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $commercial->assignRole('commercial');

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/equipes', [
            'filiale_id' => $filiale->getKey(),
            'libelle' => 'Equipe Mal Affectee',
            'responsable_id' => $commercial->getKey(),
        ]);

        $reponse->assertStatus(422);
        $this->assertArrayHasKey('responsable_id', $reponse->json('errors'));
        $this->assertDatabaseMissing('core_equipe', ['libelle' => 'Equipe Mal Affectee']);
    }

    // Un compte qui CUMULE dg_filiale et admin_groupe garde le perimetre
    // large d'admin_groupe : peut creer dans n'importe quelle filiale, et le
    // responsable reste facultatif.
    public function test_dg_filiale_cumule_avec_admin_groupe_garde_le_perimetre_large(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $autreFiliale = Filiale::factory()->for($groupe)->create();
        $cumulant = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $cumulant->assignRole(['dg_filiale', 'admin_groupe']);
        $jeton = $cumulant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/equipes', [
            'filiale_id' => $autreFiliale->getKey(),
            'libelle' => 'Equipe Cumul',
        ]);

        $reponse->assertStatus(201);
        $this->assertDatabaseHas('core_equipe', [
            'filiale_id' => $autreFiliale->getKey(),
            'libelle' => 'Equipe Cumul',
            'responsable_id' => null,
        ]);
    }

    // Non-regression : admin_groupe cree toujours une equipe sans aucune
    // restriction (n'importe quelle filiale, responsable facultatif).
    public function test_admin_groupe_cree_une_equipe_sans_restriction(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/equipes', [
            'filiale_id' => $filiale->getKey(),
            'libelle' => 'Equipe Admin',
        ]);

        $reponse->assertStatus(201);
        $this->assertDatabaseHas('core_equipe', [
            'filiale_id' => $filiale->getKey(),
            'libelle' => 'Equipe Admin',
            'responsable_id' => null,
        ]);
    }

    // Refus : responsable_commercial seul (sans dg_filiale ni admin_groupe)
    // ne peut toujours pas creer d'equipe.
    public function test_responsable_commercial_ne_peut_pas_creer_une_equipe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/equipes', [
            'filiale_id' => $filiale->getKey(),
            'libelle' => 'Equipe Refusee',
        ]);

        $reponse->assertStatus(403);
    }

    // Refus : commercial seul ne peut toujours pas creer d'equipe.
    public function test_commercial_ne_peut_pas_creer_une_equipe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $commercial = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $commercial->assignRole('commercial');
        $jeton = $commercial->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/equipes', [
            'filiale_id' => $filiale->getKey(),
            'libelle' => 'Equipe Refusee',
        ]);

        $reponse->assertStatus(403);
    }

    // Refus : dirigeant_groupe seul ne peut toujours pas creer d'equipe
    // (role de lecture transverse, pas de gestion).
    public function test_dirigeant_groupe_ne_peut_pas_creer_une_equipe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/equipes', [
            'filiale_id' => $filiale->getKey(),
            'libelle' => 'Equipe Refusee',
        ]);

        $reponse->assertStatus(403);
    }

    // Perimetre strict de la mission du 21/10/2026 : dg_filiale ne peut PAS
    // modifier une equipe existante, meme la sienne -> 403 (update() reste
    // admin_groupe seul, inchange).
    public function test_dg_filiale_ne_peut_pas_modifier_une_equipe_existante(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $equipe = Equipe::factory()->for($filiale, 'filiale')->create();

        $dgFiliale = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dgFiliale->assignRole('dg_filiale');
        $jeton = $dgFiliale->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/equipes/'.$equipe->getKey(), ['libelle' => 'Nouveau libelle']);

        $reponse->assertStatus(403);
    }

    // Perimetre strict de la mission du 21/10/2026 : dg_filiale ne peut PAS
    // archiver une equipe existante, meme la sienne (archiver() reste
    // admin_groupe seul, inchange). Aucune route HTTP n'existe pour
    // archiver() (pas de DELETE, CLAUDE.md regle 4) : verifie directement
    // au niveau de la Policy.
    public function test_dg_filiale_ne_peut_pas_archiver_une_equipe_existante(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $equipe = Equipe::factory()->for($filiale, 'filiale')->create();

        $dgFiliale = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dgFiliale->assignRole('dg_filiale');

        $this->assertTrue($dgFiliale->cannot('archiver', $equipe));
    }
}
