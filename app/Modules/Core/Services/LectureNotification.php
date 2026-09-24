<?php

namespace Modules\Core\Services;

use Illuminate\Support\Carbon;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Notification;
use Modules\Core\Models\Utilisateur;

/**
 * API-L7 ECART-L7-03 — ARCHI-L7 publie les deux routes de marquage
 * (POST /notifications/{id}/lu, POST /notifications/lues) et NOMME leur code
 * 409 ('notification_deja_lue') sans nommer AUCUN service : CLAUDE.md § «
 * la logique metier vit dans les Services, jamais dans les controleurs »
 * l'exige quand meme. Ce service COMBLE ce trou, EN ATTENTE DE CONFIRMATION
 * PAR UN ADDENDUM ARCHI-L7 (voir le rapport de livraison).
 *
 * DEUX METHODES, ET PAS UNE DE PLUS (API-L7 operationId=marquerNotificationLue
 * et operationId=marquerToutesNotificationsLues).
 */
final class LectureNotification
{
    /**
     * EF-13.1 — renseigne lu_at A L'INSTANT COURANT, RIEN D'AUTRE. LE 409
     * N'EST PAS UN SUCCES IDEMPOTENT DEGUISE (choix explicite d'API-L7) :
     * reenvoyer la requete sur une notification deja lue signale un ecart
     * entre l'etat du client et celui du serveur, jamais avale en 204.
     *
     * GARDE DEFENSIVE NON DECRITE PAR LE CONTRAT, AJOUTEE POUR NE JAMAIS
     * LAISSER REMONTER UN 500 : une notification de canal 'email' ne porte
     * JAMAIS de lu_at (CHECK (canal <> 'email' OR lu_at IS NULL)) — un
     * UPDATE qui tenterait de le renseigner violerait ce CHECK. Comme le
     * canal 'email' n'a pas d'accuse de lecture et n'en aura pas (message de
     * classe de Modules\Core\Models\Notification), la seule reponse qui ne
     * mente pas est le MEME conflit que « deja lue » : cet etat ne peut
     * jamais etre atteint pour cette ligne. Signale au rapport de livraison,
     * ce cas n'etant pas nomme par API-L7.
     */
    public function marquerLue(Notification $notification): void
    {
        if ($notification->lu_at !== null || $notification->canal === 'email') {
            throw new ConflitDonnees(
                'notification_deja_lue',
                'Cette notification est deja marquee comme lue.'
            );
        }

        $notification->forceFill(['lu_at' => Carbon::now()])->save();
    }

    /**
     * EF-13.1 — UNE SEULE REQUETE UPDATE, JAMAIS UNE BOUCLE (ARCHI-L7
     * standards.routes_imposees). PORTEE, ECRITE POUR QU'ELLE NE SOIT PAS
     * ELARGIE : destinataire_id = appelant (scope de visibilite) AND
     * lu_at IS NULL AND canal = 'application' (ARB-L7-03) — LE FILTRE SUR LE
     * CANAL EST OBLIGATOIRE ET NON COSMETIQUE : sans lui, l'UPDATE
     * tenterait de poser un lu_at sur des lignes 'email' et VIOLERAIT le
     * CHECK, faisant echouer la requete entiere en 500 des qu'un seul
     * e-mail figure parmi les non lues. Le Global Scope de filiale
     * s'applique en plus, en defense en profondeur.
     *
     * AUCUN 409 : un ensemble deja vide est un SUCCES (API-L7, dissymetrie
     * voulue avec marquerLue()).
     */
    public function marquerToutesLues(Utilisateur $utilisateur): void
    {
        Notification::visiblesPar($utilisateur)
            ->whereNull('lu_at')
            ->where('canal', 'application')
            ->update(['lu_at' => Carbon::now()]);
    }
}
