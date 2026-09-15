<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\EquipeHorsFiliale;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\ActivationModule;
use Modules\Core\Services\ServiceUtilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ADR-L1-04, US-15, CA-13 — SEUL point d'entree pour lister/modifier des
 * utilisateurs, et le contenu exact que GET /moi devra exposer.
 */
class ServiceUtilisateurTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    public function test_admin_groupe_voit_tous_les_utilisateurs(): void
    {
        $groupeA = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupeA)->create();
        $filialeB = Filiale::factory()->for($groupeA)->create();
        Utilisateur::factory()->for($filialeA, 'filiale')->create();
        Utilisateur::factory()->for($filialeB, 'filiale')->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $resultat = app(ServiceUtilisateur::class)->liste($admin, 100);

        // admin + les 2 crees = 3 (au minimum).
        $this->assertGreaterThanOrEqual(3, $resultat->total());
    }

    public function test_dg_filiale_ne_voit_que_sa_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $dg = Utilisateur::factory()->for($filialeA, 'filiale')->create();
        $dg->assignRole('dg_filiale');
        $collegueA = Utilisateur::factory()->for($filialeA, 'filiale')->create();
        Utilisateur::factory()->for($filialeB, 'filiale')->create();

        $resultat = app(ServiceUtilisateur::class)->liste($dg, 100);

        $this->assertTrue($resultat->collect()->every(fn (Utilisateur $u) => $u->filiale_id === $filialeA->getKey()));
        $this->assertTrue($resultat->collect()->pluck('id')->contains($collegueA->getKey()));
    }

    public function test_commercial_ne_voit_aucun_utilisateur(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $commercial = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $commercial->assignRole('commercial');
        Utilisateur::factory()->for($filiale, 'filiale')->create();

        $resultat = app(ServiceUtilisateur::class)->liste($commercial, 100);

        $this->assertSame(0, $resultat->total());
    }

    public function test_creation_refuse_une_equipe_hors_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        $equipeB = Equipe::factory()->for($filialeB, 'filiale')->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $this->expectException(EquipeHorsFiliale::class);

        app(ServiceUtilisateur::class)->creer([
            'filiale_id' => $filialeA->getKey(),
            'equipe_id' => $equipeB->getKey(),
            'nom' => 'Test',
            'prenom' => 'Nom',
            'email' => 'test@x.ci',
            'password' => 'Mot-de-passe-1234!',
        ], $admin);
    }

    // CA-13 : le profil ne contient JAMAIS le hachage du mot de passe.
    public function test_profil_nexpose_jamais_le_mot_de_passe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        $utilisateur = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $utilisateur->assignRole('commercial');

        $profil = app(ServiceUtilisateur::class)->profil($utilisateur, app(ActivationModule::class));

        $this->assertArrayNotHasKey('password', $profil['utilisateur']);
        $this->assertSame(['commercial'], $profil['roles']);
        $this->assertSame($filiale->getKey(), $profil['filiale_id']);
        $this->assertSame([$filiale->getKey()], $profil['perimetre']);
        $this->assertSame(['suivi'], $profil['modules_actifs']);
    }

    // Defense en profondeur : meme un toArray()/toJson() brut du modele ne
    // fuite jamais le hachage (le $hidden du modele, verifie ici comme
    // filet).
    public function test_le_modele_utilisateur_cache_toujours_le_mot_de_passe_en_serialisation(): void
    {
        $utilisateur = Utilisateur::factory()->create();

        $this->assertArrayNotHasKey('password', $utilisateur->toArray());
        $this->assertStringNotContainsString('password', $utilisateur->toJson());
    }
}
