<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Notification;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L7 § conventions.nature_de_cloisonnement_de_la_table_de_L7 —
 * « deux utilisateurs de la MEME filiale ne voient pas les memes
 * notifications » : le discriminant PRINCIPAL est le destinataire, pas la
 * filiale. Modules\Core\Models\Notification::visiblesPar() est le
 * mecanisme documente pour la future route GET /notifications
 * (« le filtre en base est where('destinataire_id', $u->id) »).
 */
class NotificationCloisonnementTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    public function test_un_destinataire_ne_voit_que_ses_propres_notifications_meme_dans_la_meme_filiale(): void
    {
        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $destinataireA = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $destinataireA->assignRole('commercial');

        $destinataireB = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $destinataireB->assignRole('commercial');

        $notificationDeA = Notification::factory()->for($filiale, 'filiale')->for($destinataireA, 'destinataire')->create();
        $notificationDeB = Notification::factory()->for($filiale, 'filiale')->for($destinataireB, 'destinataire')->create();

        $this->actingAs($destinataireA, 'sanctum');

        $visibles = Notification::visiblesPar($destinataireA)->pluck('id')->all();

        $this->assertSame([$notificationDeA->getKey()], $visibles);
        $this->assertNotContains($notificationDeB->getKey(), $visibles);
    }

    // CONTRE-EPREUVE OBLIGATOIRE (convention ARCHI-L1 reprise sur ce
    // module) : la notification de B existe bel et bien en base, le test
    // ne passerait pas s'il ne rendait rien du tout.
    public function test_contre_epreuve_la_notification_hors_scope_existe_bien_en_base(): void
    {
        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $destinataireA = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $destinataireA->assignRole('commercial');

        $destinataireB = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $destinataireB->assignRole('commercial');

        Notification::factory()->for($filiale, 'filiale')->for($destinataireA, 'destinataire')->create();
        Notification::factory()->for($filiale, 'filiale')->for($destinataireB, 'destinataire')->create();

        $this->actingAs($destinataireA, 'sanctum');

        $visibles = Notification::visiblesPar($destinataireA)->count();
        $total = DB::connection()->table('core.notification')->count();

        $this->assertSame(1, $visibles);
        $this->assertSame(2, $total);
    }

    // ARCHI-L7 § notifications.cloisonnement point (3) — filiale_id est
    // celle de l'objet DECLENCHEUR, jamais du destinataire : un
    // dirigeant_groupe (filiale_id NULL) peut recevoir une notification
    // dont filiale_id est renseignee, et la voit par destinataire des lors
    // que la filiale declenchante reste dans son perimetre de supervision
    // (defense en profondeur, Global Scope Commerciale).
    public function test_un_dirigeant_groupe_sans_filiale_voit_ses_propres_notifications_dans_son_perimetre(): void
    {
        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filiale->getKey(),
            'attribue_par' => $dirigeant->getKey(),
            'attribue_at' => now(),
        ]);

        $notification = Notification::factory()
            ->for($filiale, 'filiale')
            ->for($dirigeant, 'destinataire')
            ->create();

        $this->actingAs($dirigeant, 'sanctum');

        $visibles = Notification::visiblesPar($dirigeant)->pluck('id')->all();

        $this->assertSame([$notification->getKey()], $visibles);
    }

    // ARCHI-L7 § notifications.cloisonnement point (3), consequence VOULUE
    // ET TESTABLE : « si une filiale sort du perimetre d'un dirigeant, les
    // notifications qui s'y rapportent cessent d'etre visibles a la
    // requete suivante » — la defense en profondeur (Global Scope) prime
    // meme sur le destinataire legitime.
    public function test_un_dirigeant_groupe_ne_voit_plus_une_notification_dune_filiale_hors_perimetre(): void
    {
        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $filialeHorsPerimetre = Filiale::factory()->for($groupe)->create();

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        // Aucune ligne core.perimetre_supervision pour cette filiale :
        // hors du perimetre du dirigeant des sa creation.
        $notification = Notification::factory()
            ->for($filialeHorsPerimetre, 'filiale')
            ->for($dirigeant, 'destinataire')
            ->create();

        $this->actingAs($dirigeant, 'sanctum');

        $visibles = Notification::visiblesPar($dirigeant)->pluck('id')->all();

        $this->assertNotContains($notification->getKey(), $visibles);
        $this->assertSame([], $visibles);
    }
}
