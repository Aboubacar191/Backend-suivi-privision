<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\JournalAudit;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L1 tag Organisation (filiales, equipes) et tag Modules — bout en
 * bout, base PostgreSQL reelle.
 */
class OrganisationHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    // EF-1.1 : admin_groupe cree une filiale ; dg_filiale (lecture seule)
    // ne peut pas.
    public function test_seul_admin_groupe_cree_une_filiale(): void
    {
        $groupe = Groupe::factory()->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/filiales', [
            'groupe_id' => $groupe->getKey(),
            'code' => 'ABJ01',
            'raison_sociale' => 'Filiale Abidjan',
            'pays' => 'CI',
        ]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('code', 'ABJ01');
        $reponse->assertJsonPath('devise', 'XOF');
        // BUG-L1-03 (QA-L1) : sans refresh() dans ServiceFiliale::creer(),
        // actif (DEFAULT PostgreSQL) sortait a null dans le 201.
        $reponse->assertJsonPath('actif', true);

        $filiale = Filiale::query()->where('code', 'ABJ01')->firstOrFail();

        $dg = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dg->assignRole('dg_filiale');
        $jetonDg = $dg->createToken('api')->plainTextToken;

        // Le garde 'sanctum' (Illuminate\Auth\RequestGuard) memoise
        // l'utilisateur resolu par INSTANCE de garde, laquelle persiste
        // entre deux appels HTTP dans le MEME test (aucun redemarrage
        // d'application entre deux postJson()). Sans ce forgetGuards(), la
        // seconde requete reutiliserait le $admin resolu par la premiere,
        // meme jeton different envoye (meme mecanisme que CA-15).
        Auth::forgetGuards();

        $refuse = $this->withHeader('Authorization', 'Bearer '.$jetonDg)->postJson('/api/v1/filiales', [
            'groupe_id' => $groupe->getKey(), 'code' => 'ABJ02', 'raison_sociale' => 'Autre', 'pays' => 'CI',
        ]);
        $refuse->assertStatus(403);
        // BUG-L1-02 (QA-L1) : le renderer etait enregistre sur
        // AuthorizationException, jamais atteint (convertie en
        // AccessDeniedHttpException avant tout renderer) — le 403 sortait
        // sans code, en anglais. Enregistre desormais sur
        // AccessDeniedHttpException.
        $refuse->assertJsonPath('code', 'RG-06');
        $this->assertSame('Cette action n\'est pas autorisée.', $refuse->json('message'));
    }

    /**
     * ADDENDUM (mission BI dirigeant_groupe, 14/10/2026, decision
     * utilisateur explicite, docs/decisions.md) — core_filiale.ville, lecture
     * ET ecriture (POST, PATCH, GET).
     */
    public function test_ville_est_acceptee_en_creation_et_modification_et_null_par_defaut(): void
    {
        $groupe = Groupe::factory()->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        // Creation SANS ville : null, jamais une chaine vide ni un champ absent.
        $sansVille = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/filiales', [
            'groupe_id' => $groupe->getKey(), 'code' => 'ABJ10', 'raison_sociale' => 'Filiale Sans Ville', 'pays' => 'CI',
        ]);
        $sansVille->assertStatus(201);
        $sansVille->assertJsonPath('ville', null);

        // Creation AVEC ville.
        $avecVille = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/filiales', [
            'groupe_id' => $groupe->getKey(), 'code' => 'ABJ11', 'raison_sociale' => 'Filiale Avec Ville', 'pays' => 'CI', 'ville' => 'Abidjan',
        ]);
        $avecVille->assertStatus(201);
        $avecVille->assertJsonPath('ville', 'Abidjan');

        $filiale = Filiale::query()->where('code', 'ABJ11')->firstOrFail();

        // Modification partielle de la seule ville.
        $modifiee = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/filiales/'.$filiale->getKey(), ['ville' => 'Bouake']);
        $modifiee->assertOk();
        $modifiee->assertJsonPath('ville', 'Bouake');

        $this->assertSame('Bouake', $filiale->refresh()->ville);
    }

    /**
     * ADDENDUM (audit page Parametres dg_filiale, 05/12/2026, decision
     * utilisateur explicite) — FilialePolicy::update() etendue au dg_filiale
     * sur SA PROPRE filiale (meme condition que gererParametres()), un ecart
     * jamais voulu entre deux capacites d'administration de sa propre
     * filiale (cf. tests/Feature/Core/FilialeLogoHttpTest.php pour le meme
     * correctif sur POST /filiales/{id}/logo).
     */
    public function test_dg_filiale_peut_modifier_sa_propre_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $dgFiliale = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dgFiliale->assignRole('dg_filiale');
        $jeton = $dgFiliale->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/filiales/'.$filiale->getKey(), ['raison_sociale' => 'Nouvelle Raison Sociale']);

        $reponse->assertOk();
        $reponse->assertJsonPath('raison_sociale', 'Nouvelle Raison Sociale');
    }

    public function test_dg_filiale_ne_peut_pas_modifier_une_autre_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $dgFiliale = Utilisateur::factory()->for($filialeA, 'filiale')->create();
        $dgFiliale->assignRole('dg_filiale');
        $jeton = $dgFiliale->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/filiales/'.$filialeB->getKey(), ['raison_sociale' => 'Tentative']);

        $reponse->assertStatus(403);
    }

    // EF-1.1 : 409 si la filiale porte encore des utilisateurs actifs.
    public function test_desactiver_une_filiale_qui_porte_des_utilisateurs_actifs_renvoie_409(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        Utilisateur::factory()->for($filiale, 'filiale')->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/filiales/'.$filiale->getKey(), ['actif' => false]);

        $reponse->assertStatus(409);
        $reponse->assertJson(['code' => 'EF-1.1']);
    }

    // EF-1.2 : a l'origine, dg_filiale lisait les equipes mais ne creait rien
    // (matrice CDC § 6). ETENDU le 21/10/2026 (decision utilisateur,
    // docs/decisions.md) : dg_filiale peut desormais creer une equipe dans sa
    // propre filiale, mais DOIT y affecter un responsable_commercial valide —
    // ce payload (sans responsable_id) est donc refuse, pour une AUTRE raison
    // (422, cf. tests/Feature/Core/Http/EquipesHttpTest.php pour la matrice
    // complete des cas de succes/refus de cette extension).
    public function test_dg_filiale_sans_responsable_ne_peut_pas_creer_une_equipe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $dg = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dg->assignRole('dg_filiale');
        $jeton = $dg->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/equipes', [
            'filiale_id' => $filiale->getKey(),
            'libelle' => 'Equipe commerciale',
        ]);

        $reponse->assertStatus(422);
        $this->assertArrayHasKey('responsable_id', $reponse->json('errors'));
    }

    // BUG-L1-03 (QA-L1) : sans refresh() dans ServiceEquipe::creer(), actif
    // (DEFAULT PostgreSQL) sortait a null dans le 201.
    public function test_creation_equipe_rend_actif_non_nul(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/equipes', [
            'filiale_id' => $filiale->getKey(),
            'libelle' => 'Equipe commerciale',
        ]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('actif', true);
    }

    // responsable_id doit appartenir a la MEME filiale que l'equipe -> 422.
    public function test_responsable_hors_filiale_renvoie_422(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        $responsableAutreFiliale = Utilisateur::factory()->for($filialeB, 'filiale')->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->postJson('/api/v1/equipes', [
            'filiale_id' => $filialeA->getKey(),
            'libelle' => 'Equipe test',
            'responsable_id' => $responsableAutreFiliale->getKey(),
        ]);

        $reponse->assertStatus(422);
    }

    // US-14, CA-18 : activation/desactivation des modules par filiale,
    // reflétée immediatement sur GET /filiales/{id}/modules (invalidation
    // du cache d'activation).
    public function test_admin_active_le_module_suivi_et_le_voit_immediatement(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $avant = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/filiales/'.$filiale->getKey().'/modules');
        $avant->assertOk();
        $avant->assertJsonCount(2, 'data');
        foreach ($avant->json('data') as $ligne) {
            $this->assertFalse($ligne['actif']);
        }

        $activation = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->putJson('/api/v1/filiales/'.$filiale->getKey().'/modules', [
                'modules' => [
                    ['module' => 'suivi', 'actif' => true],
                    ['module' => 'pilotage', 'actif' => false],
                ],
            ]);
        $activation->assertOk();

        $apres = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/filiales/'.$filiale->getKey().'/modules');
        $apres->assertOk();
        $modulesActifs = collect((array) $apres->json('data'))->where('actif', true)->pluck('module')->values()->all();
        $this->assertSame(['suivi'], $modulesActifs);

        $this->assertDatabaseHas('core_journal_audit', [
            'utilisateur_id' => $admin->getKey(),
            'action' => 'activation_module',
        ]);
    }

    // Seul admin_groupe gere les modules.
    public function test_commercial_ne_peut_pas_activer_un_module(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => false]);

        $commercial = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $commercial->assignRole('commercial');
        $jeton = $commercial->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->putJson('/api/v1/filiales/'.$filiale->getKey().'/modules', [
                'modules' => [['module' => 'suivi', 'actif' => true]],
            ]);

        $reponse->assertStatus(403);
    }

    /**
     * Mission dev-backend (ecran admin_groupe /filiales-groupe, 15/10/2026,
     * docs/decisions.md) — ?avec_statistiques_administration=1 : les quatre
     * champs de StatistiquesAdministrationFiliale, RESERVE A admin_groupe.
     */
    public function test_avec_statistiques_administration_enrichit_la_liste_des_filiales_pour_admin_groupe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $dg = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dg->assignRole('dg_filiale');
        Utilisateur::factory()->for($filiale, 'filiale')->count(2)->create()->each(fn (Utilisateur $u) => $u->assignRole('commercial'));
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/filiales?avec_statistiques_administration=1');

        $reponse->assertOk();
        $ligne = $reponse->collect('data')->firstWhere('id', $filiale->getKey());
        $this->assertNotNull($ligne['statistiques_administration']);
        $this->assertSame(2, $ligne['statistiques_administration']['commerciaux']);
        $this->assertSame(['dg' => 1, 'responsable' => 0, 'commercial' => 2], $ligne['statistiques_administration']['repartition_roles']);
        $this->assertSame(['crm' => true, 'pilocom' => false], $ligne['statistiques_administration']['modules']);
    }

    // Sans le parametre, le champ reste null (comportement par defaut
    // inchange — additif).
    public function test_sans_le_parametre_statistiques_administration_reste_nul(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/filiales');

        $reponse->assertOk();
        $ligne = $reponse->collect('data')->firstWhere('id', $filiale->getKey());
        $this->assertNull($ligne['statistiques_administration']);
    }

    // Un appelant NON admin_groupe qui pose le parametre est IGNORE
    // SILENCIEUSEMENT (200, liste intacte, statistiques_administration a
    // null) — jamais un 403 sur une route ouverte aux cinq roles.
    public function test_avec_statistiques_administration_est_ignore_pour_un_role_non_admin_groupe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $dg = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dg->assignRole('dg_filiale');
        $jeton = $dg->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/filiales?avec_statistiques_administration=1');

        $reponse->assertOk();
        $ligne = $reponse->collect('data')->firstWhere('id', $filiale->getKey());
        $this->assertNull($ligne['statistiques_administration']);
    }

    // ET-P03 — le parametre ne doit jamais faire executer une requete par
    // filiale.
    public function test_avec_statistiques_administration_reste_borne_en_requetes_sur_plusieurs_filiales(): void
    {
        $groupe = Groupe::factory()->create();
        Filiale::factory()->for($groupe)->count(6)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        DB::enableQueryLog();
        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/filiales?avec_statistiques_administration=1&par_page=10');
        $nombreRequetes = count(DB::getQueryLog());
        DB::disableQueryLog();

        $reponse->assertOk();
        $this->assertLessThan(15, $nombreRequetes, '?avec_statistiques_administration ne doit jamais executer une requete par filiale (ET-P03).');
    }

    /**
     * Mission dev-backend (ecran admin_groupe /filiales-groupe, 15/10/2026,
     * docs/decisions.md) — GET /filiales/indicateurs-groupe, RESERVE A
     * admin_groupe.
     */
    public function test_indicateurs_groupe_filiales_rend_les_connexions_echecs_et_verrouillages(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $utilisateur = Utilisateur::factory()->for($filiale, 'filiale')->create();

        JournalAudit::query()->create(['utilisateur_id' => $utilisateur->getKey(), 'action' => 'connexion', 'date' => now()->subDays(3)]);
        JournalAudit::query()->create(['utilisateur_id' => $utilisateur->getKey(), 'action' => 'echec_connexion', 'date' => now()->subDays(1)]);
        JournalAudit::query()->create(['utilisateur_id' => $utilisateur->getKey(), 'action' => 'connexion', 'date' => now()->subDays(45)]);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/filiales/indicateurs-groupe');

        $reponse->assertOk();
        $reponse->assertJsonPath('connexions_30_jours', 1);
        $reponse->assertJsonPath('echecs_connexion_30_jours', 1);
        $reponse->assertJsonPath('comptes_verrouilles', 0);
    }

    public function test_indicateurs_groupe_filiales_refuse_un_role_non_admin_groupe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $dg = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dg->assignRole('dg_filiale');
        $jeton = $dg->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/filiales/indicateurs-groupe');

        $reponse->assertStatus(403);
    }
}
