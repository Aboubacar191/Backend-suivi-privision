<?php

namespace Modules\Core\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Modules\Core\Models\Notification;

/**
 * ARCHI-L7 § notifications.envoi_email — gabarit du canal 'email'. Envoye
 * SYNCHRONEMENT (Mail::to()->send(), jamais ->queue()) par Modules\Core\
 * Jobs\EnvoyerNotificationEmail, DEJA LUI-MEME en file : ce Mailable
 * N'IMPLEMENTE PAS ShouldQueue, une seconde mise en file serait redondante.
 *
 * app/Modules/Core/Mail n'est pas (encore) dans l'arborescence de CLAUDE.md
 * (au meme titre que Jobs/ et Console/Commands/ avant lui) — signale, non
 * corrige ici (hors mandat de dev-backend).
 */
final class NotificationMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(public readonly Notification $notification) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->notification->titre);
    }

    /**
     * Rendu via Modules\Core\CoreServiceProvider::boot() -- namespace de vue
     * 'core::' resolu vers app/Modules/Core/resources/views (meme patron que
     * 'suivi::pdf.devis', ADR-L4-06 regle 7). $notification est un
     * public readonly property : Mailable::buildViewData() l'expose tel
     * quel a la vue.
     */
    public function content(): Content
    {
        return new Content(view: 'core::mail.notification');
    }
}
