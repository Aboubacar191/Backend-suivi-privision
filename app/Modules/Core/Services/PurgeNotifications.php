<?php

namespace Modules\Core\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Modules\Core\Models\Notification;

/**
 * ARCHI-L7 § ADR-L7-06 -- PREMIERE SUPPRESSION PHYSIQUE PLANIFIEE DU
 * PROJET. Licite ici : core.notification ne figure NI dans la liste de
 * CLAUDE.md article 4 (piste, activite, devis, evaluation), NI dans « ce
 * que le schema interdit » de docs/schema-donnees.md. Aucune colonne
 * deleted_at n'existe ni n'est ajoutee : c'est un DELETE, pas un archivage
 * logique.
 *
 * PREDICAT DE PURGE, EXACT ET NON NEGOCIABLE (ADR-L7-06 decision point 2) :
 * created_at < aujourd'hui moins la retention ET statut_envoi <>
 * 'en_attente'. LA SECONDE CONDITION EST LA PLUS IMPORTANTE DES DEUX : une
 * notification pas encore partie n'est JAMAIS detruite, quel que soit son
 * age. La purge NE REGARDE PAS lu_at (decision point 3) : une notification
 * non lue de plus de 180 jours n'est plus actionnable.
 *
 * SANS UTILISATEUR AUTHENTIFIE, TOUTES LES FILIALES (decision point 5) :
 * appelee depuis la console, Auth::user() vaut null et le Global Scope
 * Modules\Core\Models\Scopes\FiltragePerimetreFiliale de
 * Modules\Core\Models\Notification ne filtre alors RIEN (comportement
 * documente et voulu, meme mecanisme que Modules\Pilotage\Jobs\
 * CalculerSuiviPeriode) -- AUCUN withoutGlobalScope ici, et aucun ne doit
 * y etre ajoute (seuils_qualite.occurrences_de_withoutGlobalScope_
 * hors_commentaires reste a un, la seule occurrence licite du projet etant
 * Modules\Suivi\Services\ComptesDetenus).
 */
final class PurgeNotifications
{
    /**
     * ET-P11 -- journalise le volume supprime et la duree, meme geste que
     * Modules\Pilotage\Jobs\CalculerSuiviPeriode.
     */
    public function purger(Carbon $reference): int
    {
        $retentionJours = (int) config('notifications.retention_jours');
        $borne = $reference->copy()->startOfDay()->subDays($retentionJours);

        $debut = microtime(true);

        $supprimees = Notification::query()
            ->where('created_at', '<', $borne)
            ->where('statut_envoi', '<>', 'en_attente')
            ->delete();

        $dureeMs = (int) ((microtime(true) - $debut) * 1000);

        Log::info('core.notification.purge', [
            'volume_supprime' => $supprimees,
            'retention_jours' => $retentionJours,
            'borne' => $borne->toDateString(),
            'duree_ms' => $dureeMs,
        ]);

        return $supprimees;
    }
}
