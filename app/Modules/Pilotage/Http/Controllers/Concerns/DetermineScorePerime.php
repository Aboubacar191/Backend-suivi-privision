<?php

namespace Modules\Pilotage\Http\Controllers\Concerns;

use Illuminate\Support\Carbon;

/**
 * RG-P07, EF-P4.6 — « derniere evaluation plus ancienne que
 * delai_score_perime_jours (defaut 30), OU jamais evaluee ». DEFINITION
 * UNIQUE, partagee par toutes les sorties qui portent score_perime
 * (evaluations d'une piste, ligne de pipeline, detail de probabilite) —
 * meme discipline que Suivi\Http\Resources\ActionResource::enRetard().
 *
 * ECART SIGNALE AU RAPPORT DE LIVRAISON : Modules\Core\Contracts\
 * ResolveurParametreFiliale (deja livre, hors perimetre de cette mission)
 * N'EXPOSE AUCUNE methode delaiScorePerimeJours(int $filialeId) — a la
 * difference de dureeComptabilisationMois() qui existe deja pour RG-P13.
 * ON NE SUPPOSE PAS UN REGLAGE PAR FILIALE : la valeur par defaut ecrite
 * dans le contrat (30 jours) est retenue en CONSTANTE ici, faute de
 * fournisseur. Un lot qui ajoutera ce parametre au contrat de core n'aura
 * qu'a remplacer cette constante par un appel au contrat.
 */
trait DetermineScorePerime
{
    private const DELAI_SCORE_PERIME_JOURS_PAR_DEFAUT = 30;

    /**
     * @param  \Illuminate\Support\Carbon|string|null  $derniereDate
     */
    protected function scoreEstPerime(mixed $derniereDate, int $delaiJours = self::DELAI_SCORE_PERIME_JOURS_PAR_DEFAUT): bool
    {
        if ($derniereDate === null) {
            return true;
        }

        $date = $derniereDate instanceof Carbon ? $derniereDate : Carbon::parse((string) $derniereDate);

        return $date->lt(now()->subDays($delaiJours));
    }

    protected function delaiScorePerimeJours(): int
    {
        return self::DELAI_SCORE_PERIME_JOURS_PAR_DEFAUT;
    }
}
