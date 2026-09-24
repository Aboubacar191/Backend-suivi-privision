<?php

namespace Modules\Core\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Mail\NotificationMail;
use Modules\Core\Models\Notification;
use RuntimeException;
use Throwable;

/**
 * ARCHI-L7 § notifications.envoi_email, ADR-L7-02, ADR-L7-08 — UN JOB PAR
 * LIGNE de canal 'email', dispatche par Modules\Core\Services\
 * EmissionNotification (le seul ecrivain) apres son insertion groupee.
 * FORME IDENTIQUE aux ecouteurs de L5 et au job de L6 (Modules\Pilotage\
 * Jobs\CalculerSuiviPeriode) : ShouldQueue, file 'default', tries = 5,
 * backoff [10, 60, 300, 900] — recopiee, non reinventee.
 *
 * SUCCES -> statut_envoi='envoyee' et envoye_at renseigne (handle()).
 * ECHEC DEFINITIF (destinataire introuvable, ou epuisement des tries apres
 * une Throwable -- SMTP mal configure, timeout...) -> statut_envoi='echouee',
 * envoye_at reste NULL, LA LIGNE RESTE EN BASE — jamais supprimee, jamais
 * reessayee indefiniment (failed(), seul point qui marque 'echouee'). REGLE
 * NON NEGOCIABLE (stack._principe messagerie) : un envoi non configure
 * echoue VISIBLEMENT, jamais en silence. core.utilisateur.email est
 * NOT NULL (docs/schema-donnees.md) : AUCUNE branche ne teste une adresse
 * absente, ce serait une comparaison toujours fausse.
 *
 * SANS UTILISATEUR AUTHENTIFIE EN PRODUCTION (QUEUE_CONNECTION=redis, un
 * worker separe du cycle de requete HTTP ne porte aucune session) : le
 * Global Scope Modules\Core\Models\Scopes\FiltragePerimetreFiliale de
 * Modules\Core\Models\Notification ne filtre alors RIEN — meme mecanisme,
 * documente et voulu, que Modules\Pilotage\Jobs\CalculerSuiviPeriode et
 * Modules\Core\Services\PurgeNotifications. AUCUN withoutGlobalScope ici :
 * la lecture porte sur UN SEUL identifiant DEJA CONNU (son propre
 * $notificationId, attribue par l'emetteur), jamais sur une liste a filtrer
 * par filiale — rien a cloisonner sur une lecture par cle primaire unique.
 */
final class EnvoyerNotificationEmail implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use SerializesModels;

    public string $queue = 'default';

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public readonly int $notificationId) {}

    public function handle(): void
    {
        $notification = Notification::query()->find($this->notificationId);

        // Idempotence -- une ligne deja traitee (envoyee/echouee), absente,
        // ou de canal different (dispatch fautif) n'est jamais retraitee.
        if ($notification === null || $notification->canal !== 'email' || $notification->statut_envoi !== 'en_attente') {
            return;
        }

        $destinataire = $notification->destinataire;

        if ($destinataire === null) {
            // Destinataire introuvable (etat impossible en fonctionnement
            // normal : fk_cascadantes_vers_entites_protegees = 0 interdit
            // de supprimer un utilisateur qui porte des notifications) :
            // echec DEFINITIF immediat, sans retry.
            $this->fail(new RuntimeException("Notification #{$this->notificationId} : destinataire introuvable."));

            return;
        }

        Mail::to($destinataire->email)->send(new NotificationMail($notification));

        $notification->statut_envoi = 'envoyee';
        $notification->envoye_at = now();
        $notification->save();
    }

    /**
     * ADR-L7-02 — ECHEC DEFINITIF (apres epuisement des tries, ou echec
     * immediat explicite ci-dessus) : journalise, JAMAIS avale en silence
     * (BUG-L4-08), puis statut_envoi='echouee'. La ligne reste en base.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error('core.notification.envoi_email_echoue', [
            'notification_id' => $this->notificationId,
            'exception' => $exception?->getMessage(),
        ]);

        Notification::query()
            ->where('id', $this->notificationId)
            ->update(['statut_envoi' => 'echouee']);
    }
}
