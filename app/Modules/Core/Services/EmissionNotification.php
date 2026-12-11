<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Modules\Core\Contracts\EmetteurNotification;
use Modules\Core\Jobs\EnvoyerNotificationEmail;
use Modules\Core\Models\Notification;
use Throwable;

/**
 * ARCHI-L7 § ADR-L7-01, ADR-L7-02, ADR-L7-08 --
 * UNIQUE ECRIVAIN de core_notification pour tout le projet
 * (seuils_qualite.ecrivains_de_core_notification = 1). Sur le patron de
 * Modules\Core\Services\ServiceDevis (ADR-L4-09) : un seul point
 * d'insertion, prive, atteint par une seule methode publique.
 *
 * NON-BLOCAGE (ADR-L7-08, seuils_qualite.appels_a_DB_afterCommit_hors_
 * EmissionNotification = 0) : le corps s'execute apres le commit de la
 * transaction en cours (ou immediatement si aucune n'est ouverte) --
 * -- et toute Throwable y est interceptee puis journalisee en Log::error
 * (seuils_qualite.catch_sans_journalisation_dans_les_services_de_L7 = 0),
 * JAMAIS avalee en silence (BUG-L4-08) ni propagee a l'appelant : une
 * notification ne fait jamais echouer l'acte metier qui la declenche.
 *
 * MATRICE DE CANAL NON NEGOCIABLE (ADR-L7-02) : les huit types d'EF-13.1
 * partent sur DEUX canaux (application et email, l'exigence l'ecrit
 * litteralement) ; les six autres partent sur le seul canal 'application',
 * le plus reversible sur un silence du cahier des charges. UNE LIGNE PAR
 * COUPLE (destinataire, canal), inseree EN GROUPE (docs/schema-donnees.md
 * ligne 415) : jamais une insertion par ligne.
 *
 * CYCLE DE VIE (ARCHI-L7 § notifications.cycle_de_vie) : le canal
 * 'application' nait DEJA DELIVRE (statut_envoi='envoyee', envoye_at =
 * maintenant, lu_at = NULL) -- l'index partiel ix_notification_a_envoyer ne
 * doit jamais voir passer une ligne qui ne sera jamais envoyee. Le canal
 * 'email' nait EN ATTENTE (statut_envoi='en_attente', envoye_at = NULL) ;
 * ce meme insert() DISPATCHE Core\Jobs\EnvoyerNotificationEmail (queue
 * 'default') pour CHAQUE ligne de canal 'email' qu'il vient de creer (L7b) :
 * son passage a 'envoyee' ou 'echouee' est la responsabilite EXCLUSIVE de ce
 * job, jamais de ce service.
 */
final class EmissionNotification implements EmetteurNotification
{
    /**
     * ADR-L7-02, decision point (1) -- matrice figee, pas une colonne, pas
     * une table : un changement de canal pour un type est UNE LIGNE de ce
     * tableau, zero ligne de code appelant.
     *
     * @var array<string, list<string>>
     */
    private const MATRICE_CANAL = [
        // EF-13.1 -- « dans l'application ET par e-mail », prescrit.
        'affectation_compte' => ['application', 'email'],
        'affectation_piste' => ['application', 'email'],
        'action_assignee' => ['application', 'email'],
        'devis_a_valider' => ['application', 'email'],
        'devis_valide' => ['application', 'email'],
        'devis_rejete' => ['application', 'email'],
        'conversion_a_valider' => ['application', 'email'],
        'commentaire_supervision' => ['application', 'email'],
        // EF-13.2 a EF-13.5, EF-P4.6, EF-P7.7 -- aucun canal nomme : le
        // moins intrusif, seul reversible dans le bon sens.
        'action_echeance_proche' => ['application'],
        'action_en_retard' => ['application'],
        'piste_dormante' => ['application'],
        'devis_validite_proche' => ['application'],
        'score_perime' => ['application'],
        'statut_periode_degrade' => ['application'],
    ];

    public function emettre(DemandeNotification $demande): void
    {
        DB::afterCommit(function () use ($demande): void {
            try {
                $this->inserer($demande);
            } catch (Throwable $exception) {
                Log::error('core.notification.emission_echouee', [
                    'type' => $demande->type,
                    'destinataires' => $demande->destinataires,
                    'objet_type' => $demande->objetType,
                    'objet_id' => $demande->objetId,
                    'exception' => $exception->getMessage(),
                ]);
            }
        });
    }

    private function inserer(DemandeNotification $demande): void
    {
        $canaux = self::MATRICE_CANAL[$demande->type] ?? null;

        if ($canaux === null) {
            throw new InvalidArgumentException("Type de notification inconnu : '{$demande->type}'.");
        }

        $destinataires = array_values(array_unique($demande->destinataires));

        if ($destinataires === []) {
            return;
        }

        $maintenant = now();

        $lignes = [];

        foreach ($destinataires as $destinataireId) {
            foreach ($canaux as $canal) {
                $lignes[] = [
                    'filiale_id' => $demande->filialeId,
                    'destinataire_id' => $destinataireId,
                    'type' => $demande->type,
                    'canal' => $canal,
                    'titre' => $demande->titre,
                    'message' => $demande->message,
                    'objet_type' => $demande->objetType,
                    'objet_id' => $demande->objetId,
                    // Cycle de vie -- voir le commentaire de classe.
                    'statut_envoi' => $canal === 'application' ? 'envoyee' : 'en_attente',
                    'envoye_at' => $canal === 'application' ? $maintenant : null,
                    'lu_at' => null,
                    'created_at' => $maintenant,
                    'updated_at' => $maintenant,
                ];
            }
        }

        Notification::query()->insert($lignes);

        // L7b -- dispatche UN JOB PAR LIGNE de canal 'email' qui vient
        // d'etre creee. SELECT-BACK volontaire plutot qu'un id retourne par
        // l'insertion groupee (Eloquent ne le permet pas en une seule
        // requete) : filtre sur (type, canal, created_at=$maintenant,
        // destinataire_id IN $destinataires), une combinaison propre A CET
        // APPEL. DB::table() -- jamais Notification::query() -- pour ne
        // JAMAIS dependre du Global Scope de filiale de l'utilisateur
        // courant sur cette lecture technique (aucun withoutGlobalScope
        // ajoute : seuils_qualite.occurrences_de_withoutGlobalScope_
        // hors_commentaires reste a UN, ComptesDetenus).
        if (in_array('email', $canaux, true)) {
            $idsEmail = DB::table('core_notification')
                ->where('type', $demande->type)
                ->where('canal', 'email')
                ->where('created_at', $maintenant)
                ->whereIn('destinataire_id', $destinataires)
                ->pluck('id');

            foreach ($idsEmail as $id) {
                EnvoyerNotificationEmail::dispatch((int) $id);
            }
        }
    }
}
