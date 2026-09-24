<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Notification;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * QA-L7d — PREUVE HTTP des quatre operations du tag « Notifications »
 * d'API-L7 : listerNotifications, compterNotificationsNonLues,
 * marquerNotificationLue, marquerToutesNotificationsLues.
 *
 * CE QUI EST MESURE ICI, ET PAS SEULEMENT RELU :
 *  - le FILTRE DISCRIMINANT destinataire_id (le cloisonnement principal de
 *    cette table, invariant 1 du contrat) : personne ne lit les
 *    notifications d'autrui, dg_filiale, dirigeant_groupe et admin_groupe
 *    compris ;
 *  - la partition 404/403 sur le SEUL chemin a {id} du contrat ;
 *  - le plafonnement de par_page a 100, JAMAIS un 422 ;
 *  - l'EGALITE du nombre de requetes entre 5 et 500 notifications, qui est
 *    la preuve de l'absence de N+1 (le plafond n'en est pas une).
 */
class NotificationsHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Groupe $groupe;

    private Filiale $filialeA;

    private Filiale $filialeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $this->groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($this->groupe)->create();
        $this->filialeB = Filiale::factory()->for($this->groupe)->create();
    }

    /**
     * Illuminate\Auth\RequestGuard memoise le PREMIER utilisateur resolu :
     * meme convention que tests/Feature/Pilotage/PilotageHttpTest.php.
     */
    private function requeteAvec(Utilisateur $utilisateur, ?int $filialeContexte = null): static
    {
        Auth::forgetGuards();

        $requete = $this->withHeader('Authorization', 'Bearer '.$utilisateur->createToken('api')->plainTextToken);

        if ($filialeContexte !== null) {
            $requete = $requete->withHeader('X-Filiale-Id', (string) $filialeContexte);
        }

        return $requete;
    }

    private function commercial(Filiale $filiale): Utilisateur
    {
        $utilisateur = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $utilisateur->assignRole('commercial');

        return $utilisateur;
    }

    /**
     * @param  array<string, mixed>  $attributs
     */
    private function notificationPour(Utilisateur $destinataire, Filiale $filiale, array $attributs = []): Notification
    {
        return Notification::factory()->create([
            'filiale_id' => $filiale->getKey(),
            'destinataire_id' => $destinataire->getKey(),
            ...$attributs,
        ]);
    }

    /**
     * @param  callable(): mixed  $appel
     * @return list<string>
     */
    private function requetesSqlDe(callable $appel): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $appel();

        $journal = DB::getQueryLog();
        DB::disableQueryLog();
        DB::flushQueryLog();

        return array_map(static fn (array $ligne): string => (string) $ligne['query'], $journal);
    }

    // ------------------------------------------------------------------
    // GET /notifications — operationId=listerNotifications
    // ------------------------------------------------------------------

    public function test_liste_rend_la_forme_publiee_et_les_seules_notifications_de_lappelant(): void
    {
        $alice = $this->commercial($this->filialeA);
        $bob = $this->commercial($this->filialeA);

        $sienne = $this->notificationPour($alice, $this->filialeA, [
            'type' => 'devis_a_valider',
            'titre' => 'Un devis attend votre validation',
            'objet_type' => 'devis',
            'objet_id' => 42,
        ]);
        $this->notificationPour($bob, $this->filialeA);
        $this->notificationPour($bob, $this->filialeA);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/notifications');

        $reponse->assertOk();
        $reponse->assertJsonCount(1, 'data');
        // CA-19bis : meta.total est compte APRES le filtre discriminant,
        // jamais sur la table (3 lignes existent, 1 seule est a Alice).
        $reponse->assertJsonPath('meta.total', 1);
        $reponse->assertJsonPath('meta.page', 1);
        $reponse->assertJsonPath('meta.par_page', 25);
        $reponse->assertJsonPath('meta.total_pages', 1);
        $reponse->assertJsonPath('data.0.id', $sienne->getKey());
        $reponse->assertJsonPath('data.0.filiale_id', $this->filialeA->getKey());
        $reponse->assertJsonPath('data.0.type', 'devis_a_valider');
        $reponse->assertJsonPath('data.0.canal', 'application');
        $reponse->assertJsonPath('data.0.objet_type', 'devis');
        $reponse->assertJsonPath('data.0.objet_id', 42);
        $reponse->assertJsonPath('data.0.lu_at', null);

        // Liste BLANCHE stricte : destinataire_id, updated_at, created_by et
        // tout objet imbrique sont ABSENTS (API-L7 schema Notification).
        $premier = $reponse->json('data.0');
        $this->assertSame(
            ['id', 'filiale_id', 'type', 'canal', 'titre', 'message', 'objet_type', 'objet_id', 'statut_envoi', 'envoye_at', 'lu_at', 'created_at'],
            array_keys($premier)
        );
    }

    public function test_liste_ne_fuit_pas_les_notifications_dun_autre_destinataire_meme_pour_dg_filiale(): void
    {
        $commercial = $this->commercial($this->filialeA);
        $dg = Utilisateur::factory()->for($this->filialeA, 'filiale')->create();
        $dg->assignRole('dg_filiale');

        $this->notificationPour($commercial, $this->filialeA);
        $this->notificationPour($commercial, $this->filialeA);

        $reponse = $this->requeteAvec($dg)->getJson('/api/v1/notifications');

        $reponse->assertOk();
        $reponse->assertJsonCount(0, 'data');
        $reponse->assertJsonPath('meta.total', 0);
    }

    public function test_liste_ne_fuit_pas_les_notifications_dun_autre_destinataire_meme_pour_dirigeant_groupe(): void
    {
        $commercial = $this->commercial($this->filialeA);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $this->filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $this->notificationPour($commercial, $this->filialeA);

        $reponse = $this->requeteAvec($dirigeant)->getJson('/api/v1/notifications');

        $reponse->assertOk();
        $reponse->assertJsonCount(0, 'data');
        $reponse->assertJsonPath('meta.total', 0);
    }

    public function test_admin_groupe_recoit_un_ensemble_vide_et_cest_un_succes(): void
    {
        $commercial = $this->commercial($this->filialeA);
        $this->notificationPour($commercial, $this->filialeA);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $reponse = $this->requeteAvec($admin)->getJson('/api/v1/notifications');

        $reponse->assertOk();
        $reponse->assertJsonCount(0, 'data');
        $reponse->assertJsonPath('meta.total', 0);
    }

    public function test_liste_est_triee_created_at_desc_puis_id_desc(): void
    {
        $alice = $this->commercial($this->filialeA);

        $ancienne = $this->notificationPour($alice, $this->filialeA);
        $ancienne->forceFill(['created_at' => now()->subDays(3)])->save();

        $exAequoA = $this->notificationPour($alice, $this->filialeA);
        $exAequoA->forceFill(['created_at' => now()->subDay()])->save();

        $exAequoB = $this->notificationPour($alice, $this->filialeA);
        $exAequoB->forceFill(['created_at' => now()->subDay()])->save();

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/notifications');

        $reponse->assertOk();
        // created_at DESC, puis id DESC en depart d'egalite.
        $reponse->assertJsonPath('data.0.id', $exAequoB->getKey());
        $reponse->assertJsonPath('data.1.id', $exAequoA->getKey());
        $reponse->assertJsonPath('data.2.id', $ancienne->getKey());
    }

    public function test_filtre_lu_zero_ne_rend_que_les_non_lues(): void
    {
        $alice = $this->commercial($this->filialeA);

        $nonLue = $this->notificationPour($alice, $this->filialeA);
        $this->notificationPour($alice, $this->filialeA, ['lu_at' => now()]);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/notifications?lu=0');

        $reponse->assertOk();
        $reponse->assertJsonCount(1, 'data');
        $reponse->assertJsonPath('data.0.id', $nonLue->getKey());
    }

    public function test_filtre_lu_un_ne_rend_que_les_lues(): void
    {
        $alice = $this->commercial($this->filialeA);

        $this->notificationPour($alice, $this->filialeA);
        $lue = $this->notificationPour($alice, $this->filialeA, ['lu_at' => now()]);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/notifications?lu=1');

        $reponse->assertOk();
        $reponse->assertJsonCount(1, 'data');
        $reponse->assertJsonPath('data.0.id', $lue->getKey());
    }

    /**
     * ECART MESURE, NON CORRIGE — API-L7 publie ?lu avec schema
     * { "type": "boolean" }, dont la serialisation canonique en chaine de
     * requete (OpenAPI style=form) est « lu=true » / « lu=false ». Le code
     * livre valide avec la regle Laravel 'boolean', qui n'accepte QUE
     * {true, false, 0, 1, '0', '1'} et REJETTE les chaines 'true'/'false' :
     * le client qui suit le contrat a la lettre recoit 422.
     *
     * CE N'EST PAS UNE DECOUVERTE : la convention inverse est DEJA ECRITE
     * dans le projet, en toutes lettres, dans Modules\Core\Http\Controllers\
     * ContactController::index() (« Pas de request->validate(['actif' =>
     * 'boolean'] : la regle Laravel 'boolean' n'accepte QUE ... pas les
     * chaines de requete 'true'/'false' qu'un client HTTP envoie
     * naturellement »), et tests/Feature/Core/Http/ContactsHttpTest.php
     * appelle bien « ?actif=false ». L7d ne l'a pas suivie.
     *
     * Ce test FIGE LE COMPORTEMENT OBSERVE et nomme l'ecart ; il ne le
     * valide pas.
     */
    public function test_ecart_filtre_lu_false_la_forme_canonique_du_contrat_rend_422(): void
    {
        $alice = $this->commercial($this->filialeA);
        $this->notificationPour($alice, $this->filialeA);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/notifications?lu=false');

        $reponse->assertStatus(422);
        $reponse->assertJsonPath('errors.lu.0', 'The lu field must be true or false.');
    }

    public function test_filtre_type_restreint_a_un_type(): void
    {
        $alice = $this->commercial($this->filialeA);

        $attendue = $this->notificationPour($alice, $this->filialeA, ['type' => 'piste_dormante']);
        $this->notificationPour($alice, $this->filialeA, ['type' => 'devis_valide']);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/notifications?type=piste_dormante');

        $reponse->assertOk();
        $reponse->assertJsonCount(1, 'data');
        $reponse->assertJsonPath('data.0.id', $attendue->getKey());
    }

    public function test_par_page_au_dela_de_cent_est_ramene_jamais_rejete(): void
    {
        $alice = $this->commercial($this->filialeA);
        $this->notificationPour($alice, $this->filialeA);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/notifications?par_page=500');

        $reponse->assertOk();
        $reponse->assertJsonPath('meta.par_page', 100);
    }

    public function test_par_page_inferieur_a_un_est_un_422_de_forme_sans_code(): void
    {
        $alice = $this->commercial($this->filialeA);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/notifications?par_page=0');

        $reponse->assertStatus(422);
        $reponse->assertJsonStructure(['message', 'errors']);
        $reponse->assertJsonMissingPath('code');
    }

    public function test_type_hors_enumeration_est_un_422(): void
    {
        $alice = $this->commercial($this->filialeA);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/notifications?type=type_invente');

        $reponse->assertStatus(422);
    }

    public function test_du_posterieur_a_au_est_un_422(): void
    {
        $alice = $this->commercial($this->filialeA);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/notifications?du=2026-09-30&au=2026-09-01');

        $reponse->assertStatus(422);
    }

    public function test_sans_jeton_la_liste_rend_401(): void
    {
        $this->getJson('/api/v1/notifications')->assertStatus(401);
    }

    public function test_nombre_de_requetes_identique_pour_cinq_et_cinq_cents_notifications(): void
    {
        $petit = $this->commercial($this->filialeA);
        $grand = $this->commercial($this->filialeA);

        $this->insererEnMasse($petit, $this->filialeA, 5);
        $this->insererEnMasse($grand, $this->filialeA, 500);

        // CHAUFFE HORS MESURE : le cache de permissions spatie se remplit a
        // la PREMIERE verification de role du processus et fait une requete
        // de moins ensuite. Sans cette chauffe, la mesure compterait cette
        // asymetrie de cache et non un N+1.
        $this->requeteAvec($petit)->getJson('/api/v1/notifications?par_page=100')->assertOk();
        $this->requeteAvec($grand)->getJson('/api/v1/notifications?par_page=100')->assertOk();

        $requetesPetit = $this->requetesSqlDe(function () use ($petit): void {
            $this->requeteAvec($petit)->getJson('/api/v1/notifications?par_page=100')->assertOk();
        });

        $requetesGrand = $this->requetesSqlDe(function () use ($grand): void {
            $this->requeteAvec($grand)->getJson('/api/v1/notifications?par_page=100')->assertOk();
        });

        fwrite(STDERR, sprintf(
            "\n[ARCHI-L7] GET /notifications -- 5 notifications : %d requetes -- 500 : %d requetes\n",
            count($requetesPetit),
            count($requetesGrand)
        ));

        $this->assertSame(
            count($requetesPetit),
            count($requetesGrand),
            'EGALITE DU NOMBRE DE REQUETES : 5 notifications -> '.count($requetesPetit).', 500 -> '.count($requetesGrand)
        );
        $this->assertLessThanOrEqual(12, count($requetesGrand), 'budget ARCHI-L7 requetes_max_ecran_liste = 12');
    }

    private function insererEnMasse(Utilisateur $destinataire, Filiale $filiale, int $nombre): void
    {
        $lignes = [];

        for ($i = 0; $i < $nombre; $i++) {
            $lignes[] = [
                'filiale_id' => $filiale->getKey(),
                'destinataire_id' => $destinataire->getKey(),
                'type' => 'affectation_piste',
                'canal' => 'application',
                'titre' => 'Notification '.$i,
                'message' => 'Message '.$i,
                'objet_type' => null,
                'objet_id' => null,
                'statut_envoi' => 'envoyee',
                'envoye_at' => now(),
                'lu_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        foreach (array_chunk($lignes, 100) as $paquet) {
            DB::table('core.notification')->insert($paquet);
        }
    }

    // ------------------------------------------------------------------
    // GET /notifications/compteur — operationId=compterNotificationsNonLues
    // ------------------------------------------------------------------

    public function test_compteur_rend_un_seul_champ_non_lues(): void
    {
        $alice = $this->commercial($this->filialeA);

        $this->notificationPour($alice, $this->filialeA);
        $this->notificationPour($alice, $this->filialeA);
        $this->notificationPour($alice, $this->filialeA, ['lu_at' => now()]);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/notifications/compteur');

        $reponse->assertOk();
        $reponse->assertExactJson(['non_lues' => 2]);
    }

    public function test_compteur_exclut_le_canal_email_pour_que_le_badge_puisse_redescendre_a_zero(): void
    {
        $alice = $this->commercial($this->filialeA);

        Notification::factory()->email()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'destinataire_id' => $alice->getKey(),
        ]);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/notifications/compteur');

        $reponse->assertOk();
        $reponse->assertExactJson(['non_lues' => 0]);
    }

    public function test_compteur_ne_compte_pas_les_notifications_dautrui(): void
    {
        $alice = $this->commercial($this->filialeA);
        $bob = $this->commercial($this->filialeA);

        $this->notificationPour($bob, $this->filialeA);
        $this->notificationPour($bob, $this->filialeA);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/notifications/compteur');

        $reponse->assertOk();
        $reponse->assertExactJson(['non_lues' => 0]);
    }

    public function test_compteur_nemet_quune_seule_requete_sur_core_notification(): void
    {
        $alice = $this->commercial($this->filialeA);
        $this->notificationPour($alice, $this->filialeA);
        $this->notificationPour($alice, $this->filialeA);

        $requetes = $this->requetesSqlDe(function () use ($alice): void {
            $this->requeteAvec($alice)->getJson('/api/v1/notifications/compteur')->assertOk();
        });

        $surLaTable = array_values(array_filter(
            $requetes,
            static fn (string $sql): bool => str_contains($sql, 'core"."notification') || str_contains($sql, 'core.notification')
        ));

        $this->assertCount(1, $surLaTable, "budget d'API-L7 : UN SEUL COUNT. Requetes vues : \n".implode("\n", $surLaTable));
        $this->assertStringContainsString('count(*)', $surLaTable[0]);
    }

    public function test_compteur_sans_jeton_rend_401(): void
    {
        $this->getJson('/api/v1/notifications/compteur')->assertStatus(401);
    }

    // ------------------------------------------------------------------
    // POST /notifications/{id}/lu — operationId=marquerNotificationLue
    // ------------------------------------------------------------------

    public function test_marquer_lue_rend_204_sans_corps_et_renseigne_lu_at(): void
    {
        $alice = $this->commercial($this->filialeA);
        $notification = $this->notificationPour($alice, $this->filialeA);

        $reponse = $this->requeteAvec($alice)->postJson('/api/v1/notifications/'.$notification->getKey().'/lu');

        $reponse->assertNoContent();
        $this->assertSame('', $reponse->getContent());
        $this->assertNotNull($notification->fresh()?->lu_at);
    }

    public function test_marquer_lue_ne_touche_aucun_autre_champ(): void
    {
        $alice = $this->commercial($this->filialeA);
        $notification = $this->notificationPour($alice, $this->filialeA, [
            'statut_envoi' => 'envoyee',
            'titre' => 'Titre initial',
            'message' => 'Message initial',
        ]);

        $this->requeteAvec($alice)->postJson('/api/v1/notifications/'.$notification->getKey().'/lu')->assertNoContent();

        $relue = $notification->fresh();
        $this->assertNotNull($relue);
        $this->assertSame('envoyee', $relue->statut_envoi);
        $this->assertSame('Titre initial', $relue->titre);
        $this->assertSame('Message initial', $relue->message);
    }

    public function test_marquer_lue_la_notification_dautrui_rend_404_et_jamais_403(): void
    {
        $alice = $this->commercial($this->filialeA);
        $bob = $this->commercial($this->filialeA);
        $notification = $this->notificationPour($bob, $this->filialeA);

        $reponse = $this->requeteAvec($alice)->postJson('/api/v1/notifications/'.$notification->getKey().'/lu');

        $reponse->assertStatus(404);
        $this->assertNull($notification->fresh()?->lu_at);
    }

    public function test_marquer_lue_par_dg_filiale_sur_la_notification_dun_subordonne_rend_404(): void
    {
        $commercial = $this->commercial($this->filialeA);
        $dg = Utilisateur::factory()->for($this->filialeA, 'filiale')->create();
        $dg->assignRole('dg_filiale');

        $notification = $this->notificationPour($commercial, $this->filialeA);

        $this->requeteAvec($dg)
            ->postJson('/api/v1/notifications/'.$notification->getKey().'/lu')
            ->assertStatus(404);
    }

    public function test_marquer_lue_par_dirigeant_groupe_sur_la_notification_dun_tiers_rend_404(): void
    {
        $commercial = $this->commercial($this->filialeA);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $this->filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $notification = $this->notificationPour($commercial, $this->filialeA);

        $this->requeteAvec($dirigeant)
            ->postJson('/api/v1/notifications/'.$notification->getKey().'/lu')
            ->assertStatus(404);
    }

    public function test_marquer_lue_une_notification_inexistante_rend_404(): void
    {
        $alice = $this->commercial($this->filialeA);

        $this->requeteAvec($alice)->postJson('/api/v1/notifications/999999/lu')->assertStatus(404);
    }

    public function test_identifiant_non_numerique_rend_404_jamais_500(): void
    {
        $alice = $this->commercial($this->filialeA);

        $this->requeteAvec($alice)->postJson('/api/v1/notifications/abc/lu')->assertStatus(404);
    }

    public function test_marquer_lue_deux_fois_rend_409_notification_deja_lue(): void
    {
        $alice = $this->commercial($this->filialeA);
        $notification = $this->notificationPour($alice, $this->filialeA);

        $this->requeteAvec($alice)->postJson('/api/v1/notifications/'.$notification->getKey().'/lu')->assertNoContent();

        $reponse = $this->requeteAvec($alice)->postJson('/api/v1/notifications/'.$notification->getKey().'/lu');

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'notification_deja_lue');
    }

    /**
     * ECART MESURE, NON CORRIGE — API-L7 (409 de marquerNotificationLue)
     * ecrit : « CAUSE UNIQUE, COMPTEE ET NON ESTIMEE : lu_at est DEJA
     * renseigne sur cette notification. Il n'y en a pas d'autre ». Le code
     * livre (Modules\Core\Services\LectureNotification::marquerLue) en
     * compte DEUX : il jette le MEME 409 sur une notification de canal
     * 'email' JAMAIS LUE, pour ne pas violer le CHECK de table. Ce test
     * FIGE LE COMPORTEMENT OBSERVE et nomme l'ecart ; il ne le valide pas.
     */
    public function test_ecart_marquer_lue_sur_canal_email_jamais_lue_rend_aussi_409(): void
    {
        $alice = $this->commercial($this->filialeA);
        $notification = Notification::factory()->email()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'destinataire_id' => $alice->getKey(),
        ]);

        $this->assertNull($notification->lu_at, 'le cas teste est bien une notification JAMAIS lue');

        $reponse = $this->requeteAvec($alice)->postJson('/api/v1/notifications/'.$notification->getKey().'/lu');

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'notification_deja_lue');
    }

    public function test_marquer_lue_hors_global_scope_de_filiale_rend_404(): void
    {
        // Le destinataire est bien l'appelant, mais la notification porte la
        // filiale de l'OBJET DECLENCHEUR, ici hors des filiales autorisees
        // du commercial : le Global Scope l'exclut en defense en profondeur.
        $alice = $this->commercial($this->filialeA);
        $notification = $this->notificationPour($alice, $this->filialeB);

        $this->requeteAvec($alice)
            ->postJson('/api/v1/notifications/'.$notification->getKey().'/lu')
            ->assertStatus(404);
    }

    // ------------------------------------------------------------------
    // POST /notifications/lues — operationId=marquerToutesNotificationsLues
    // ------------------------------------------------------------------

    public function test_marquer_toutes_lues_rend_204_et_ne_touche_que_les_siennes(): void
    {
        $alice = $this->commercial($this->filialeA);
        $bob = $this->commercial($this->filialeA);

        $sienneUne = $this->notificationPour($alice, $this->filialeA);
        $sienneDeux = $this->notificationPour($alice, $this->filialeA);
        $celleDeBob = $this->notificationPour($bob, $this->filialeA);

        $reponse = $this->requeteAvec($alice)->postJson('/api/v1/notifications/lues');

        $reponse->assertNoContent();
        $this->assertSame('', $reponse->getContent());
        $this->assertNotNull($sienneUne->fresh()?->lu_at);
        $this->assertNotNull($sienneDeux->fresh()?->lu_at);
        $this->assertNull($celleDeBob->fresh()?->lu_at, 'AUCUNE notification d\'autrui ne doit etre marquee');
    }

    public function test_marquer_toutes_lues_laisse_le_canal_email_intact(): void
    {
        $alice = $this->commercial($this->filialeA);

        $email = Notification::factory()->email()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'destinataire_id' => $alice->getKey(),
        ]);
        $application = $this->notificationPour($alice, $this->filialeA);

        $this->requeteAvec($alice)->postJson('/api/v1/notifications/lues')->assertNoContent();

        $this->assertNull($email->fresh()?->lu_at, 'le CHECK (canal <> email OR lu_at IS NULL) interdit ce marquage');
        $this->assertNotNull($application->fresh()?->lu_at);
    }

    public function test_marquer_toutes_lues_sans_aucune_non_lue_est_un_succes_jamais_un_409(): void
    {
        $alice = $this->commercial($this->filialeA);

        $this->requeteAvec($alice)->postJson('/api/v1/notifications/lues')->assertNoContent();
    }

    public function test_marquer_toutes_lues_nemet_quun_seul_update_quel_que_soit_le_volume(): void
    {
        $petit = $this->commercial($this->filialeA);
        $grand = $this->commercial($this->filialeA);

        $this->insererEnMasse($petit, $this->filialeA, 3);
        $this->insererEnMasse($grand, $this->filialeA, 300);

        // CHAUFFE HORS MESURE du cache de permissions spatie (voir plus haut).
        $this->requeteAvec($petit)->getJson('/api/v1/notifications/compteur')->assertOk();
        $this->requeteAvec($grand)->getJson('/api/v1/notifications/compteur')->assertOk();

        $requetesPetit = $this->requetesSqlDe(function () use ($petit): void {
            $this->requeteAvec($petit)->postJson('/api/v1/notifications/lues')->assertNoContent();
        });

        $requetesGrand = $this->requetesSqlDe(function () use ($grand): void {
            $this->requeteAvec($grand)->postJson('/api/v1/notifications/lues')->assertNoContent();
        });

        fwrite(STDERR, sprintf(
            "\n[ARCHI-L7] POST /notifications/lues -- 3 non lues : %d requetes -- 300 : %d requetes\n",
            count($requetesPetit),
            count($requetesGrand)
        ));

        $this->assertSame(
            count($requetesPetit),
            count($requetesGrand),
            'EGALITE DU NOMBRE DE REQUETES : 3 -> '.count($requetesPetit).', 300 -> '.count($requetesGrand)
        );

        // L'UPDATE de last_used_at de Sanctum est exclu : il est constant et
        // ne porte pas sur core.notification.
        $updates = array_values(array_filter(
            $requetesGrand,
            static fn (string $sql): bool => str_starts_with(strtolower(trim($sql)), 'update')
                && (str_contains($sql, 'core"."notification') || str_contains($sql, 'core.notification'))
        ));
        $this->assertCount(1, $updates, "UNE SEULE REQUETE UPDATE, JAMAIS UNE BOUCLE. Vues : \n".implode("\n", $requetesGrand));
    }

    public function test_marquer_toutes_lues_sans_jeton_rend_401(): void
    {
        $this->postJson('/api/v1/notifications/lues')->assertStatus(401);
    }
}
