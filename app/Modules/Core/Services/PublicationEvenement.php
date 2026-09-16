<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * ARCHI-L2 § ADR-L2-01 point (5), couche 2 — SEUL POINT D'EMISSION
 * D'EVENEMENT DU PROJET. RGL2-01 : un ecouteur qui echoue ne bloque JAMAIS
 * l'action d'origine. Trois couches se cumulent pour le tenir ; celle-ci est
 * la deuxieme :
 *   - couche 1 : chaque ecouteur de suivi/pilotage est un JOB (ShouldQueue,
 *     connexion redis, file 'default', tries=5, backoff [10,60,300,900]) —
 *     hors perimetre de L2 (aucun ecouteur n'existe encore) ;
 *   - couche 2 : ICI. Si Redis est indisponible, le push en file leve APRES
 *     le commit — l'action metier est deja durable, mais l'appelant
 *     recevrait un 500 pour une action REUSSIE sans ce garde-fou ;
 *   - couche 3 : idempotence de l'ecouteur (exigee, verifiee a L3/L5).
 *
 * AUCUN autre service n'appelle event() ni Event::dispatch() directement
 * (seuils_qualite.appels_directs_a_event_ou_dispatch_hors_PublicationEvenement
 * = 0, verifie par commande ET par tests/Unit/Architecture) : un service qui
 * emettrait directement contournerait ce try/catch.
 */
class PublicationEvenement
{
    /**
     * Publie un evenement core. NE RELEVE JAMAIS : une exception de
     * dispatch (Redis injoignable, ecouteur synchrone de test qui leve...)
     * est journalisee en CRITICAL avec la charge utile COMPLETE serialisee,
     * puis avalee. Un evenement perdu est alors rejouable a la main depuis
     * le journal (dette_assumee, ADR-L2-01 option C ecartee).
     */
    public function publier(object $evenement): void
    {
        try {
            Event::dispatch($evenement);
        } catch (Throwable $exception) {
            Log::critical('publication_evenement : echec de dispatch (action d\'origine non bloquee, RGL2-01)', [
                'evenement' => $evenement::class,
                'charge_utile' => get_object_vars($evenement),
                'exception' => $exception->getMessage(),
            ]);
        }
    }
}
