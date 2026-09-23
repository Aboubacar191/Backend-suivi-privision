<?php

namespace Modules\Pilotage\Http\Controllers\Concerns;

use Illuminate\Support\Carbon;
use Modules\Core\Contracts\ResolveurParametreFiliale;

/**
 * RG-P07, EF-P4.6 — « derniere evaluation plus ancienne que
 * delai_score_perime_jours (parametre de la filiale), OU jamais evaluee ».
 * DEFINITION UNIQUE, partagee par toutes les sorties qui portent
 * score_perime (evaluations d'une piste, ligne de pipeline, detail de
 * probabilite) — meme discipline que Suivi\Http\Resources\ActionResource::
 * enRetard().
 *
 * ADR-L6-08, CLOT BUG-L5-03 : Modules\Core\Contracts\ResolveurParametreFiliale
 * expose desormais delaiScorePerimeJours(int $filialeId), lue REELLEMENT en
 * base par Modules\Core\Services\ParametresFilialeEnBase (repli sur le
 * defaut compose pour les filiales sans reglage explicite). LU DANS LE
 * PARAMETRE DE LA FILIALE, jamais code en dur — meme discipline que
 * dureeComptabilisationMois() pour RG-P13. Le contrat, deja injecte par le
 * controleur consommateur, est PASSE EN PARAMETRE a chaque methode : un
 * trait n'a pas de constructeur qui lui soit propre (meme patron que
 * Concerns\DeriveValeurPisteEtSource::valeurEtSourcePourPiste).
 */
trait DetermineScorePerime
{
    /**
     * @param  Carbon|string|null  $derniereDate
     */
    protected function scoreEstPerime(ResolveurParametreFiliale $parametres, int $filialeId, mixed $derniereDate): bool
    {
        if ($derniereDate === null) {
            return true;
        }

        $date = $derniereDate instanceof Carbon ? $derniereDate : Carbon::parse((string) $derniereDate);

        return $date->lt(now()->subDays($this->delaiScorePerimeJours($parametres, $filialeId)));
    }

    protected function delaiScorePerimeJours(ResolveurParametreFiliale $parametres, int $filialeId): int
    {
        return $parametres->delaiScorePerimeJours($filialeId);
    }
}
