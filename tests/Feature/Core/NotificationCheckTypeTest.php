<?php

namespace Tests\Feature\Core;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Tests\TestCase;

/**
 * ARCHI-L7 § ADR-L7-01 — preuve, contre PostgreSQL reel, que
 * chk_notification_type REFUSE une valeur hors liste. SQLSTATE 23514
 * ("check_violation") observe, pas suppose.
 */
class NotificationCheckTypeTest extends TestCase
{
    use RefreshDatabase;

    public function test_le_check_de_type_refuse_une_valeur_hors_liste(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $destinataire = Utilisateur::factory()->for($filiale, 'filiale')->create();

        try {
            DB::table('core_notification')->insert([
                'filiale_id' => $filiale->getKey(),
                'destinataire_id' => $destinataire->getKey(),
                'type' => 'type_qui_nexiste_pas',
                'canal' => 'application',
                'titre' => 'Titre',
                'message' => 'Message',
                'statut_envoi' => 'envoyee',
                'envoye_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->fail('Une valeur de type hors liste aurait du etre refusee par chk_notification_type.');
        } catch (QueryException $exception) {
            $this->assertContains((string) $exception->getCode(), ['23514', 'HY000'], 'SQLSTATE attendu : 23514 (PG) ou HY000/3819 (MySQL check_violation).');
            $this->assertStringContainsString('chk_notification_type', $exception->getMessage());
        }
    }

    public function test_le_check_de_canal_refuse_une_valeur_hors_liste(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $destinataire = Utilisateur::factory()->for($filiale, 'filiale')->create();

        try {
            DB::table('core_notification')->insert([
                'filiale_id' => $filiale->getKey(),
                'destinataire_id' => $destinataire->getKey(),
                'type' => 'affectation_piste',
                'canal' => 'sms',
                'titre' => 'Titre',
                'message' => 'Message',
                'statut_envoi' => 'en_attente',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->fail('Un canal hors liste aurait du etre refuse par chk_notification_canal.');
        } catch (QueryException $exception) {
            $this->assertContains((string) $exception->getCode(), ['23514', 'HY000']);
            $this->assertStringContainsString('chk_notification_canal', $exception->getMessage());
        }
    }
}
