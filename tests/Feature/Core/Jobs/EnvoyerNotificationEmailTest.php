<?php

namespace Tests\Feature\Core\Jobs;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Jobs\EnvoyerNotificationEmail;
use Modules\Core\Mail\NotificationMail;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Notification;
use Modules\Core\Models\Utilisateur;
use Tests\TestCase;

/**
 * ARCHI-L7 § notifications.envoi_email, ADR-L7-02 — SUCCES ->
 * statut_envoi='envoyee' et envoye_at renseigne ; ECHEC DEFINITIF ->
 * statut_envoi='echouee', envoye_at reste NULL, la ligne reste en base.
 */
class EnvoyerNotificationEmailTest extends TestCase
{
    use RefreshDatabase;

    private function filiale(): Filiale
    {
        return Filiale::factory()->for(Groupe::factory())->create();
    }

    public function test_un_envoi_reussi_marque_la_ligne_envoyee_et_renseigne_envoye_at(): void
    {
        Mail::fake();

        $filiale = $this->filiale();
        $destinataire = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $notification = Notification::factory()->email()->create([
            'filiale_id' => $filiale->getKey(),
            'destinataire_id' => $destinataire->getKey(),
        ]);

        (new EnvoyerNotificationEmail($notification->getKey()))->handle();

        $notification->refresh();
        $this->assertSame('envoyee', $notification->statut_envoi);
        $this->assertNotNull($notification->envoye_at);

        Mail::assertSent(NotificationMail::class, fn (NotificationMail $mail): bool => $mail->hasTo($destinataire->email)
            && $mail->notification->getKey() === $notification->getKey());
    }

    /**
     * handle() NE CAPTURE RIEN LUI-MEME : une Throwable levee par Mail::send()
     * (SMTP indisponible, timeout...) se PROPAGE, pour que le mecanisme
     * standard de Laravel (tries, backoff, puis failed() a l'epuisement)
     * s'applique -- un catch local court-circuiterait les tries et
     * marquerait 'echouee' des la premiere panne transitoire.
     */
    public function test_un_echec_denvoi_se_propage_et_ne_marque_rien_de_lui_meme(): void
    {
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('SMTP indisponible.'));

        $filiale = $this->filiale();
        $destinataire = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $notification = Notification::factory()->email()->create([
            'filiale_id' => $filiale->getKey(),
            'destinataire_id' => $destinataire->getKey(),
        ]);

        try {
            (new EnvoyerNotificationEmail($notification->getKey()))->handle();
            $this->fail('Une exception etait attendue.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('SMTP indisponible.', $exception->getMessage());
        }

        $notification->refresh();
        $this->assertSame('en_attente', $notification->statut_envoi, 'failed() est le SEUL point qui marque echouee.');
        $this->assertNull($notification->envoye_at);
    }

    public function test_une_ligne_deja_traitee_nest_pas_retraitee(): void
    {
        Mail::fake();

        $filiale = $this->filiale();
        $destinataire = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $notification = Notification::factory()->email()->envoyee()->create([
            'filiale_id' => $filiale->getKey(),
            'destinataire_id' => $destinataire->getKey(),
        ]);
        $envoyeAtInitial = $notification->envoye_at;

        (new EnvoyerNotificationEmail($notification->getKey()))->handle();

        $notification->refresh();
        $this->assertSame('envoyee', $notification->statut_envoi);
        $this->assertTrue($notification->envoye_at->equalTo($envoyeAtInitial));

        Mail::assertNothingSent();
    }

    /**
     * ADR-L7-02 — « une notification echouee ... n'est jamais supprimee ni
     * reessayee indefiniment : elle est visible, comptable et
     * diagnosticable. » failed() est le SEUL point qui marque 'echouee', et
     * la ligne RESTE EN BASE.
     */
    public function test_failed_marque_la_ligne_echouee_et_journalise_sans_la_supprimer(): void
    {
        $log = Log::spy();

        $filiale = $this->filiale();
        $destinataire = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $notification = Notification::factory()->email()->create([
            'filiale_id' => $filiale->getKey(),
            'destinataire_id' => $destinataire->getKey(),
        ]);

        (new EnvoyerNotificationEmail($notification->getKey()))->failed(new \RuntimeException('SMTP indisponible.'));

        $this->assertSame(1, Notification::query()->where('id', $notification->getKey())->count());
        $notification->refresh();
        $this->assertSame('echouee', $notification->statut_envoi);
        $this->assertNull($notification->envoye_at);

        $log->shouldHaveReceived('error')->once()->withArgs(
            fn (string $message): bool => $message === 'core.notification.envoi_email_echoue'
        );
    }
}
