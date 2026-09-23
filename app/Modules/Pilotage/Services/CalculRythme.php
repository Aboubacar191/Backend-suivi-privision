<?php

namespace Modules\Pilotage\Services;

use Illuminate\Support\Carbon;

/**
 * RG-P16 — docs/calculs.md § 5. NOM IMPOSE. FONCTION PURE : ne persiste
 * rien, ne lit aucune table.
 *
 *   resteAFaire(volume) = requis_total - realise_a_date
 *   moisRestants        = mois ENTIERS entre aujourd'hui et jeu.date_fin, MINIMUM 1
 *   rythme(volume)      = ceilDiv(resteAFaire(volume), moisRestants)
 *
 * JAMAIS requis_total / duree_totale : le retard doit augmenter l'effort
 * restant (docs/calculs.md ligne 111).
 *
 * HORLOGE TESTABLE (ARCHI-L6 seuils_qualite.sources_de_la_date_du_jour_hors_now) :
 * la date du jour passe EXCLUSIVEMENT par Carbon::now(), controlable par
 * Carbon::setTestNow(). Aucun appel a date(), time(), mktime(),
 * strtotime() ni new DateTime.
 */
final class CalculRythme
{
    /**
     * @param  int  $requisTotal  volume total requis sur la periode (entier)
     * @param  int  $realiseADate  volume deja realise (entier)
     * @param  Carbon  $dateFin  jeu_hypotheses.date_fin
     */
    public function rythme(int $requisTotal, int $realiseADate, Carbon $dateFin): int
    {
        $resteAFaire = $requisTotal - $realiseADate;

        if ($resteAFaire <= 0) {
            return 0;
        }

        $moisRestants = max(1, $this->moisEntiersRestants($dateFin));

        return CalculCascade::ceilDiv($resteAFaire, $moisRestants);
    }

    /**
     * Mois ENTIERS entre aujourd'hui et $dateFin. Peut etre negatif ou nul
     * si $dateFin est aujourd'hui ou dans le passe ; le MINIMUM 1 est
     * applique par l'appelant, pas ici, pour garder cette methode nommable
     * et testable seule.
     */
    private function moisEntiersRestants(Carbon $dateFin): int
    {
        return (int) Carbon::now()->startOfDay()->diffInMonths($dateFin->copy()->startOfDay(), false);
    }
}
