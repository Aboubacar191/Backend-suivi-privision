<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Notification;
use Modules\Core\Services\PurgeNotifications;
use Tests\TestCase;

/**
 * ARCHI-L7 § ADR-L7-06 — PREMIERE SUPPRESSION PHYSIQUE PLANIFIEE DU PROJET.
 * PREDICAT EXACT : created_at < aujourd'hui moins la retention (180 jours,
 * config/notifications.php) ET statut_envoi <> 'en_attente'. La seconde
 * condition est LA PLUS IMPORTANTE DES DEUX : une notification pas encore
 * partie n'est JAMAIS purgee, quel que soit son age. La purge NE REGARDE
 * PAS lu_at.
 */
class PurgeNotificationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_une_notification_envoyee_de_plus_de_180_jours_est_supprimee(): void
    {
        $notification = Notification::factory()->envoyee()->create();
        $notification->forceFill(['created_at' => now()->subDays(181)])->save();

        (new PurgeNotifications)->purger(Carbon::now());

        $this->assertDatabaseMissing('core_notification', ['id' => $notification->getKey()]);
    }

    public function test_une_notification_envoyee_de_moins_de_180_jours_est_conservee(): void
    {
        $notification = Notification::factory()->envoyee()->create();
        $notification->forceFill(['created_at' => now()->subDays(179)])->save();

        (new PurgeNotifications)->purger(Carbon::now());

        $this->assertDatabaseHas('core_notification', ['id' => $notification->getKey()]);
    }

    // LE CAS QUI COMPTE (ADR-L7-06) : jamais purger une notification en
    // attente, quel que soit son age.
    public function test_une_notification_en_attente_nest_jamais_purgee_meme_tres_ancienne(): void
    {
        $notification = Notification::factory()->email()->enAttente()->create();
        $notification->forceFill(['created_at' => now()->subDays(400)])->save();

        (new PurgeNotifications)->purger(Carbon::now());

        $this->assertDatabaseHas('core_notification', ['id' => $notification->getKey()]);
    }

    public function test_une_notification_echouee_de_plus_de_180_jours_est_supprimee(): void
    {
        $notification = Notification::factory()->email()->echouee()->create();
        $notification->forceFill(['created_at' => now()->subDays(181)])->save();

        (new PurgeNotifications)->purger(Carbon::now());

        $this->assertDatabaseMissing('core_notification', ['id' => $notification->getKey()]);
    }

    // La purge NE REGARDE PAS lu_at (ADR-L7-06 decision point 3) : une
    // notification non lue ancienne est tout de meme purgee.
    public function test_une_notification_ancienne_non_lue_est_tout_de_meme_purgee(): void
    {
        $notification = Notification::factory()->envoyee()->create();
        $notification->forceFill(['created_at' => now()->subDays(181), 'lu_at' => null])->save();

        (new PurgeNotifications)->purger(Carbon::now());

        $this->assertDatabaseMissing('core_notification', ['id' => $notification->getKey()]);
    }

    public function test_le_volume_supprime_est_retourne(): void
    {
        $aSupprimer = Notification::factory()->envoyee()->count(3)->create();

        foreach ($aSupprimer as $notification) {
            $notification->forceFill(['created_at' => now()->subDays(181)])->save();
        }

        $aConserver = Notification::factory()->envoyee()->create();
        $aConserver->forceFill(['created_at' => now()->subDays(10)])->save();

        $supprimees = (new PurgeNotifications)->purger(Carbon::now());

        $this->assertSame(3, $supprimees);
    }
}
