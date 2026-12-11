<?php

namespace Tests\Feature\Core\Http;

use Database\Factories\Core\UtilisateurFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Spatie\Permission\Models\Role;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L1 tag Utilisateurs — GET/POST /utilisateurs, PATCH /{id},
 * POST /{id}/desactiver — CA-19, CA-20, pagination, N+1.
 */
class UtilisateursHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    // CA-19, volet structure : admin_groupe gere bien la structure et les
    // acces (creation d'un utilisateur).
    public function test_ca19_admin_groupe_cree_un_utilisateur_sans_mot_de_passe_transmis(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/utilisateurs', [
            'nom' => 'Diallo',
            'prenom' => 'Fatou',
            'email' => 'fatou.diallo@pilocom.test',
            'filiale_id' => $filiale->getKey(),
            'roles' => ['commercial'],
        ]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('email', 'fatou.diallo@pilocom.test');
        $reponse->assertJsonPath('roles', ['commercial']);
        // BUG-L1-03 (QA-L1) : sans refresh() dans ServiceUtilisateur::creer(),
        // actif (DEFAULT PostgreSQL) sortait a null dans le 201.
        $reponse->assertJsonPath('actif', true);
        $this->assertStringNotContainsString('password', $reponse->getContent());

        $cree = Utilisateur::query()->where('email', 'fatou.diallo@pilocom.test')->firstOrFail();
        $this->assertTrue($cree->hasRole('commercial'));
        // EF-1.5 : le mot de passe genere est ALEATOIRE et INUTILISABLE tel
        // quel — jamais le mot de passe par defaut des fabriques de test.
        $this->assertNotSame(UtilisateurFactory::motDePasseClair(), $cree->password);
    }

    // CA-19, volet structure : commercial (role commercial, pas admin) ne
    // peut pas creer d'utilisateur -> 403.
    public function test_commercial_ne_peut_pas_creer_un_utilisateur(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $commercial = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $commercial->assignRole('commercial');
        $jeton = $commercial->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/utilisateurs', [
            'nom' => 'X', 'prenom' => 'Y', 'email' => 'x@y.test', 'roles' => ['commercial'],
        ]);

        $reponse->assertStatus(403);
        $reponse->assertJsonPath('code', 'RG-06'); // BUG-L1-02 (QA-L1)
    }

    // Email deja utilise -> 409 code EF-1.3 (pas 422).
    public function test_email_deja_pris_renvoie_409(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        Utilisateur::factory()->for($filiale, 'filiale')->create(['email' => 'existe@pilocom.test']);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/utilisateurs', [
            'nom' => 'A', 'prenom' => 'B', 'email' => 'existe@pilocom.test', 'roles' => ['commercial'],
        ]);

        $reponse->assertStatus(409);
        $reponse->assertJson(['code' => 'EF-1.3']);
    }

    // actif transmis sur PATCH /utilisateurs/{id} -> 422 (seule voie :
    // POST /utilisateurs/{id}/desactiver).
    public function test_actif_transmis_sur_patch_renvoie_422(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $cible = Utilisateur::factory()->for($filiale, 'filiale')->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/utilisateurs/'.$cible->getKey(), ['actif' => false]);

        $reponse->assertStatus(422);
    }

    // CA-20 : la desactivation appelle le contrat RG-23. Correctif audit-UX
    // F-11 (Modules\Core\Services\PortefeuillePistes desormais reellement
    // liee dans CoreServiceProvider) : une cible SANS aucun engagement
    // resout 'conforme' sur les deux verifications, plus aucune n'est
    // 'indetermine' — voir test_ca20_desactivation_bloquee_par_une_piste_active
    // ci-dessous pour la preuve que l'engagement, lui, bloque bien.
    public function test_ca20_desactivation_aboutit_conforme_sans_engagement(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $cible = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $cible->assignRole('commercial');

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/utilisateurs/'.$cible->getKey().'/desactiver');

        $reponse->assertOk();
        $reponse->assertJsonPath('etat_verification', 'conforme');
        $reponse->assertJsonPath('utilisateur.actif', false);
        $this->assertSame([], $reponse->json('avertissements'));

        $this->assertDatabaseHas('core_journal_audit', [
            'utilisateur_id' => $admin->getKey(),
            'action' => 'desactivation_utilisateur',
        ]);

        // Le jeton du compte desactive cesse de fonctionner immediatement
        // (ADR-L1-08, cas limite SPEC-L1).
        $this->assertSame(0, $cible->fresh()->tokens()->count());
    }

    // Correctif audit-UX F-11 — pendant HTTP du test deja existant dans
    // DesactivationUtilisateurTest : un porteur de piste active bloque la
    // desactivation avec un 409, RG-23, au lieu d'aboutir silencieusement.
    public function test_ca20_desactivation_bloquee_par_une_piste_active(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $cible = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $cible->assignRole('commercial');

        Piste::factory()->create([
            'filiale_id' => $filiale->getKey(),
            'porteur_id' => $cible->getKey(),
            'statut' => 'en_cours',
            'archive' => false,
        ]);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/utilisateurs/'.$cible->getKey().'/desactiver');

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'RG-23');
        $this->assertTrue($cible->fresh()->actif, 'un porteur de piste active reste actif (RG-23).');
    }

    // Un utilisateur desactive dont le jeton Sanctum est encore valide ne
    // peut plus rien faire : le garde verifie utilisateur.actif a chaque
    // requete (ADR-L1-08, couche 2).
    public function test_jeton_dun_compte_desactive_cesse_de_fonctionner(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $cible = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $cible->assignRole('commercial');
        $jetonCible = $cible->createToken('api')->plainTextToken;

        // Desactivation par UPDATE direct (pas par le service), pour
        // prouver la couche 2 (garde) independamment de la couche 1
        // (purge par le service).
        $cible->forceFill(['actif' => false])->save();

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jetonCible)->getJson('/api/v1/moi');

        $reponse->assertStatus(401);
    }

    // Pagination : defaut 25, un par_page=1000 est RAMENE a 100, jamais
    // honore, jamais rejete.
    public function test_pagination_par_page_est_plafonnee_a_cent(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        Utilisateur::factory()->for($filiale, 'filiale')->count(120)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $defaut = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/utilisateurs');
        $defaut->assertOk();
        $defaut->assertJsonPath('meta.par_page', 25);
        $this->assertCount(25, $defaut->json('data'));

        $trop = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/utilisateurs?par_page=1000');
        $trop->assertOk();
        $trop->assertJsonPath('meta.par_page', 100);
        $this->assertCount(100, $trop->json('data'));
        $this->assertLessThanOrEqual(100, count($trop->json('data')));
    }

    // equipe_id hors perimetre : JAMAIS elargissant, liste vide plutot
    // qu'une erreur (API-L1 § listerUtilisateurs).
    public function test_filtre_equipe_id_hors_perimetre_rend_une_liste_vide(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        $equipeA = Equipe::factory()->for($filialeA, 'filiale')->create();
        $equipeB = Equipe::factory()->for($filialeB, 'filiale')->create();

        $dgA = Utilisateur::factory()->for($filialeA, 'filiale')->create();
        $dgA->assignRole('dg_filiale');
        $jeton = $dgA->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/utilisateurs?equipe_id='.$equipeB->getKey());

        $reponse->assertOk();
        $this->assertSame([], $reponse->json('data'));
    }

    // Aucune requete N+1 sur GET /utilisateurs (docs/tests.md §5).
    public function test_aucune_requete_n_plus_un_sur_la_liste_des_utilisateurs(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $equipe = Equipe::factory()->for($filiale, 'filiale')->create();
        Utilisateur::factory()->for($filiale, 'filiale')->count(30)->create(['equipe_id' => $equipe->getKey()]);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        DB::enableQueryLog();
        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/utilisateurs?par_page=30');
        $nombreRequetes = count(DB::getQueryLog());
        DB::disableQueryLog();

        $reponse->assertOk();
        $this->assertLessThan(15, $nombreRequetes, 'La liste des utilisateurs ne doit pas generer de N+1 (docs/tests.md §5).');
    }

    /*
     * ------------------------------------------------------------------
     * PARTIE 1 (decision utilisateur du 14/10/2026, docs/decisions.md) —
     * SUPPRESSION du role administrateur_filiale (introduit le 2026-10-01,
     * etendu le 13/10/2026), TOUTES ses capacites REPORTEES SUR dg_filiale.
     * Les tests ci-dessous REMPLACENT ceux d'administrateur_filiale (meme
     * comportement exact, seul le role porteur change) : aucun test
     * administrateur_filiale ne subsiste, ce role n'existe plus.
     * ------------------------------------------------------------------
     */

    // administrateur_filiale n'est plus un role assignable : refuse en 422
    // de forme (Rule::in de EcritureUtilisateurRequest), PAS en 403 — c'est
    // une erreur de VALIDATION (la valeur soumise n'appartient plus a la
    // liste blanche), pas une erreur d'autorisation.
    public function test_administrateur_filiale_nest_plus_un_role_assignable(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/utilisateurs', [
            'nom' => 'X', 'prenom' => 'Y', 'email' => 'x.y3@pilocom.test', 'roles' => ['administrateur_filiale'],
        ]);

        $reponse->assertStatus(422);
        $this->assertArrayHasKey('roles.0', $reponse->json('errors'));
    }

    // Migration de donnees : un compte qui porte ENCORE administrateur_
    // filiale (role toujours present dans la table spatie roles, meme
    // retire du seeder) est reattribue a dg_filiale par la commande dediee,
    // SANS perdre d'autre role eventuellement cumule.
    public function test_commande_reattribution_administrateur_filiale_bascule_vers_dg_filiale(): void
    {
        Role::findOrCreate('administrateur_filiale', 'web');

        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $compte = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $compte->assignRole('administrateur_filiale');

        $this->artisan('core:reattribuer-administrateur-filiale-vers-dg-filiale')
            ->assertExitCode(0);

        $compte->refresh();
        $this->assertTrue($compte->hasRole('dg_filiale'));
        $this->assertFalse($compte->hasRole('administrateur_filiale'));
    }

    // Idempotence : un second passage, ou un passage sur un jeu de donnees
    // ou personne ne porte plus le role, n'echoue pas et ne fait rien.
    public function test_commande_reattribution_est_idempotente_quand_personne_ne_porte_le_role(): void
    {
        $this->artisan('core:reattribuer-administrateur-filiale-vers-dg-filiale')
            ->assertExitCode(0);
    }

    // Cas de succes : dg_filiale cree un commercial DANS sa propre filiale
    // (filiale_id omis -> force a celle de l'auteur).
    public function test_dg_filiale_cree_un_commercial_dans_sa_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $dgFiliale = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dgFiliale->assignRole('dg_filiale');
        $jeton = $dgFiliale->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/utilisateurs', [
            'nom' => 'Kone',
            'prenom' => 'Awa',
            'email' => 'awa.kone@pilocom.test',
            'roles' => ['commercial'],
        ]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('roles', ['commercial']);

        $cree = Utilisateur::query()->where('email', 'awa.kone@pilocom.test')->firstOrFail();
        $this->assertSame($filiale->getKey(), $cree->filiale_id);
    }

    // Refus : attribuer un role GROUPE (admin_groupe) est une escalade de
    // privilege, jamais permise a dg_filiale.
    public function test_dg_filiale_ne_peut_pas_creer_un_admin_groupe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $dgFiliale = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dgFiliale->assignRole('dg_filiale');
        $jeton = $dgFiliale->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/utilisateurs', [
            'nom' => 'X', 'prenom' => 'Y', 'email' => 'x.y4@pilocom.test', 'roles' => ['admin_groupe'],
        ]);

        $reponse->assertStatus(403);
        $reponse->assertJsonPath('code', 'role_hors_perimetre_dg_filiale');
        $this->assertDatabaseMissing('core_utilisateur', ['email' => 'x.y4@pilocom.test']);
    }

    // Refus : creer un compte dans une AUTRE filiale que la sienne, jamais
    // de correction silencieuse (filiale_id explicitement different).
    public function test_dg_filiale_ne_peut_pas_creer_dans_une_autre_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        $dgFiliale = Utilisateur::factory()->for($filialeA, 'filiale')->create();
        $dgFiliale->assignRole('dg_filiale');
        $jeton = $dgFiliale->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/utilisateurs', [
            'nom' => 'X', 'prenom' => 'Y', 'email' => 'x.y5@pilocom.test',
            'filiale_id' => $filialeB->getKey(), 'roles' => ['commercial'],
        ]);

        $reponse->assertStatus(403);
        $reponse->assertJsonPath('code', 'filiale_hors_perimetre_dg_filiale');
        $this->assertDatabaseMissing('core_utilisateur', ['email' => 'x.y5@pilocom.test']);
    }

    // Cas de succes : modification d'un utilisateur de sa propre filiale,
    // ajout du role responsable_commercial (role de filiale, attribuable).
    public function test_dg_filiale_modifie_un_utilisateur_de_sa_filiale_en_ajoutant_responsable_commercial(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $cible = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $cible->assignRole('commercial');

        $dgFiliale = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dgFiliale->assignRole('dg_filiale');
        $jeton = $dgFiliale->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/utilisateurs/'.$cible->getKey(), ['roles' => ['commercial', 'responsable_commercial']]);

        $reponse->assertOk();
        $this->assertTrue($cible->fresh()->hasRole('responsable_commercial'));
    }

    // Refus : ajouter un role GROUPE (dirigeant_groupe) a quelqu'un, meme en
    // modification.
    public function test_dg_filiale_ne_peut_pas_ajouter_dirigeant_groupe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $cible = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $cible->assignRole('commercial');

        $dgFiliale = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dgFiliale->assignRole('dg_filiale');
        $jeton = $dgFiliale->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/utilisateurs/'.$cible->getKey(), ['roles' => ['dirigeant_groupe']]);

        $reponse->assertStatus(403);
        $reponse->assertJsonPath('code', 'role_hors_perimetre_dg_filiale');
        $this->assertFalse($cible->fresh()->hasRole('dirigeant_groupe'));
    }

    // Refus : un compte qui porte deja un role GROUPE (admin_groupe) ne peut
    // jamais etre touche par dg_filiale, MEME SI filiale_id coincide par
    // accident (admin_groupe a filiale_id nullable, peut donc etre
    // renseigne) — garde portee par UtilisateurPolicy::update(), 403
    // generique RG-06 (Policy qui refuse, pas d'exception dediee).
    public function test_dg_filiale_ne_peut_pas_modifier_un_compte_admin_groupe_meme_si_filiale_coincide(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $cibleAdminGroupe = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $cibleAdminGroupe->assignRole('admin_groupe');

        $dgFiliale = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dgFiliale->assignRole('dg_filiale');
        $jeton = $dgFiliale->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/utilisateurs/'.$cibleAdminGroupe->getKey(), ['fonction' => 'Test']);

        $reponse->assertStatus(403);
        $reponse->assertJsonPath('code', 'RG-06');
    }

    // Un compte qui CUMULE dg_filiale et admin_groupe garde les pleins
    // pouvoirs d'admin_groupe (conventions.roles_cumules, EC-03) : la
    // restriction de perimetre ne s'applique pas a lui.
    public function test_dg_filiale_cumule_avec_admin_groupe_garde_les_pleins_pouvoirs(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $autreFiliale = Filiale::factory()->for($groupe)->create();
        $cumulant = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $cumulant->assignRole(['dg_filiale', 'admin_groupe']);
        $jeton = $cumulant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/utilisateurs', [
            'nom' => 'X', 'prenom' => 'Y', 'email' => 'cumul-dg@pilocom.test',
            'filiale_id' => $autreFiliale->getKey(), 'roles' => ['admin_groupe'],
        ]);

        $reponse->assertStatus(201);
    }

    /*
     * ------------------------------------------------------------------
     * PARTIE 2 (decision utilisateur du 14/10/2026, docs/decisions.md) —
     * responsable_commercial gere les comptes commercial de SA PROPRE
     * EQUIPE. NOUVELLE capacite, INDEPENDANTE de la PARTIE 1 ci-dessus.
     * ------------------------------------------------------------------
     */

    // Cas de succes : responsable_commercial cree un commercial DANS sa
    // propre equipe (filiale_id ET equipe_id omis -> forces a ceux de
    // l'auteur).
    public function test_responsable_commercial_cree_un_commercial_dans_son_equipe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $equipe = Equipe::factory()->for($filiale, 'filiale')->create();
        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create(['equipe_id' => $equipe->getKey()]);
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/utilisateurs', [
            'nom' => 'Traore',
            'prenom' => 'Issa',
            'email' => 'issa.traore@pilocom.test',
            'roles' => ['commercial'],
        ]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('roles', ['commercial']);

        $cree = Utilisateur::query()->where('email', 'issa.traore@pilocom.test')->firstOrFail();
        $this->assertSame($filiale->getKey(), $cree->filiale_id);
        $this->assertSame($equipe->getKey(), $cree->equipe_id);
    }

    // Refus : creer un pair responsable_commercial est une escalade de
    // privilege dans son propre perimetre, jamais permise.
    public function test_responsable_commercial_ne_peut_pas_creer_un_responsable_commercial(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $equipe = Equipe::factory()->for($filiale, 'filiale')->create();
        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create(['equipe_id' => $equipe->getKey()]);
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/utilisateurs', [
            'nom' => 'X', 'prenom' => 'Y', 'email' => 'x.y6@pilocom.test', 'roles' => ['responsable_commercial'],
        ]);

        $reponse->assertStatus(403);
        $reponse->assertJsonPath('code', 'role_hors_perimetre_responsable_commercial');
        $this->assertDatabaseMissing('core_utilisateur', ['email' => 'x.y6@pilocom.test']);
    }

    // Refus : creer un dg_filiale est hors de son perimetre, a fortiori.
    public function test_responsable_commercial_ne_peut_pas_creer_un_dg_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $equipe = Equipe::factory()->for($filiale, 'filiale')->create();
        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create(['equipe_id' => $equipe->getKey()]);
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/utilisateurs', [
            'nom' => 'X', 'prenom' => 'Y', 'email' => 'x.y7@pilocom.test', 'roles' => ['dg_filiale'],
        ]);

        $reponse->assertStatus(403);
        $reponse->assertJsonPath('code', 'role_hors_perimetre_responsable_commercial');
        $this->assertDatabaseMissing('core_utilisateur', ['email' => 'x.y7@pilocom.test']);
    }

    // Refus : creer un commercial dans une AUTRE equipe que la sienne,
    // jamais de correction silencieuse (equipe_id explicitement
    // differente). filiale_id fourni EGALE a la sienne pour isoler le
    // refus sur l'equipe (sinon 422 required_with avant meme d'atteindre
    // le Service).
    public function test_responsable_commercial_ne_peut_pas_creer_dans_une_autre_equipe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $equipeA = Equipe::factory()->for($filiale, 'filiale')->create();
        $equipeB = Equipe::factory()->for($filiale, 'filiale')->create();
        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create(['equipe_id' => $equipeA->getKey()]);
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/utilisateurs', [
            'nom' => 'X', 'prenom' => 'Y', 'email' => 'x.y8@pilocom.test',
            'filiale_id' => $filiale->getKey(), 'equipe_id' => $equipeB->getKey(), 'roles' => ['commercial'],
        ]);

        $reponse->assertStatus(403);
        $reponse->assertJsonPath('code', 'equipe_hors_perimetre_responsable_commercial');
        $this->assertDatabaseMissing('core_utilisateur', ['email' => 'x.y8@pilocom.test']);
    }

    // Cas de succes : responsable_commercial desactive un commercial de SA
    // PROPRE EQUIPE (RG-23 elargie, decision utilisateur du 14/10/2026).
    public function test_responsable_commercial_desactive_un_commercial_de_son_equipe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $equipe = Equipe::factory()->for($filiale, 'filiale')->create();
        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create(['equipe_id' => $equipe->getKey()]);
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $cible = Utilisateur::factory()->for($filiale, 'filiale')->create(['equipe_id' => $equipe->getKey()]);
        $cible->assignRole('commercial');

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/utilisateurs/'.$cible->getKey().'/desactiver');

        $reponse->assertOk();
        $reponse->assertJsonPath('utilisateur.actif', false);
    }

    // Refus : un pair responsable_commercial, meme dans la meme equipe,
    // n'est jamais une cible valide (le role exclusif commercial n'est pas
    // porte).
    public function test_responsable_commercial_ne_peut_pas_desactiver_un_pair_responsable_commercial_meme_dans_son_equipe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $equipe = Equipe::factory()->for($filiale, 'filiale')->create();
        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create(['equipe_id' => $equipe->getKey()]);
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $pair = Utilisateur::factory()->for($filiale, 'filiale')->create(['equipe_id' => $equipe->getKey()]);
        $pair->assignRole('responsable_commercial');

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/utilisateurs/'.$pair->getKey().'/desactiver');

        $reponse->assertStatus(403);
        $this->assertTrue($pair->fresh()->actif);
    }

    // Refus : un commercial d'une AUTRE equipe est invisible a
    // visiblesPar() (inchange par cette mission) -> 404, jamais 403 (pas
    // d'oracle d'enumeration).
    public function test_responsable_commercial_ne_peut_pas_desactiver_un_commercial_dune_autre_equipe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $equipeA = Equipe::factory()->for($filiale, 'filiale')->create();
        $equipeB = Equipe::factory()->for($filiale, 'filiale')->create();
        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create(['equipe_id' => $equipeA->getKey()]);
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $cible = Utilisateur::factory()->for($filiale, 'filiale')->create(['equipe_id' => $equipeB->getKey()]);
        $cible->assignRole('commercial');

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/utilisateurs/'.$cible->getKey().'/desactiver');

        $reponse->assertStatus(404);
        $this->assertTrue($cible->fresh()->actif);
    }

    // POST /utilisateurs/{id}/reactiver — audit du 2026-12-05, miroir
    // STRICT de desactiver() (UtilisateurPolicy::reactiver() delegue
    // litteralement a desactiver()). admin_groupe reactive n'importe qui.
    public function test_admin_groupe_reactive_un_utilisateur_desactive(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $cible = Utilisateur::factory()->for($filiale, 'filiale')->create(['actif' => false]);
        $cible->assignRole('commercial');

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/utilisateurs/'.$cible->getKey().'/reactiver');

        $reponse->assertOk();
        $reponse->assertJsonPath('actif', true);
        $this->assertTrue($cible->fresh()->actif);

        $this->assertDatabaseHas('core_journal_audit', [
            'utilisateur_id' => $admin->getKey(),
            'action' => 'reactivation_utilisateur',
        ]);
    }

    // Cas de succes symetrique : responsable_commercial reactive un
    // commercial de SA PROPRE EQUIPE (meme garde que la desactivation).
    public function test_responsable_commercial_reactive_un_commercial_de_son_equipe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $equipe = Equipe::factory()->for($filiale, 'filiale')->create();
        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create(['equipe_id' => $equipe->getKey()]);
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $cible = Utilisateur::factory()->for($filiale, 'filiale')->create(['equipe_id' => $equipe->getKey(), 'actif' => false]);
        $cible->assignRole('commercial');

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/utilisateurs/'.$cible->getKey().'/reactiver');

        $reponse->assertOk();
        $this->assertTrue($cible->fresh()->actif);
    }

    // Refus : dg_filiale n'obtient PAS cette capacite (decision utilisateur
    // du 2026-12-05, aucune extension par rapport a desactiver()), meme
    // dans sa propre filiale.
    public function test_dg_filiale_ne_peut_pas_reactiver_un_utilisateur_de_sa_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $dg = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dg->assignRole('dg_filiale');
        $jeton = $dg->createToken('api')->plainTextToken;

        $cible = Utilisateur::factory()->for($filiale, 'filiale')->create(['actif' => false]);
        $cible->assignRole('commercial');

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/utilisateurs/'.$cible->getKey().'/reactiver');

        $reponse->assertStatus(403);
        $this->assertFalse($cible->fresh()->actif);
    }

    /**
     * Mission dev-backend (ecran admin_groupe /utilisateurs, 15/10/2026,
     * docs/decisions.md) — GET /utilisateurs/indicateurs-groupe, RESERVE A
     * admin_groupe.
     */
    public function test_indicateurs_groupe_utilisateurs_rend_le_pourcentage_de_deux_facteurs_et_les_verrouillages(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create(['deux_facteurs' => true]);
        $admin->assignRole('admin_groupe');

        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $dg = Utilisateur::factory()->for($filiale, 'filiale')->create(['deux_facteurs' => false]);
        $dg->assignRole('dg_filiale');

        $commercialSans2fa = Utilisateur::factory()->for($filiale, 'filiale')->create(['deux_facteurs' => false]);
        $commercialSans2fa->assignRole('commercial');

        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/utilisateurs/indicateurs-groupe');

        $reponse->assertOk();
        // Deux comptes sensibles actifs (admin, dg) : un seul avec deux_facteurs=true.
        $reponse->assertJsonPath('deux_facteurs.numerateur', 1);
        $reponse->assertJsonPath('deux_facteurs.denominateur', 2);
        $reponse->assertJsonPath('deux_facteurs.valeur', '0.5000');
        $reponse->assertJsonPath('commerciaux_sans_deux_facteurs', 1);
        $reponse->assertJsonPath('comptes_verrouilles', 0);
    }

    public function test_indicateurs_groupe_utilisateurs_refuse_un_role_non_admin_groupe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $dg = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dg->assignRole('dg_filiale');
        $jeton = $dg->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/utilisateurs/indicateurs-groupe');

        $reponse->assertStatus(403);
    }
}
