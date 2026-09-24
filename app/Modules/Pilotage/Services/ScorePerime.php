<?php

namespace Modules\Pilotage\Services;

use Illuminate\Support\Carbon;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Models\Piste;

/**
 * API-L7 components.schemas.ScoresPerimesResume, RG-P07, EF-P4.6 — ARCHI-L7
 * § structure_des_services_de_L7.pilotage demande que le critere de
 * peremption « n'existe QU'ICI » et que le trait deja livre, Modules\
 * Pilotage\Http\Controllers\Concerns\DetermineScorePerime, DELEGUE a ce
 * service plutot que de porter sa propre copie. CETTE MISSION (L7d) NE
 * TOUCHE PAS ce trait ni les trois controleurs geles qui le consomment
 * (Evaluation, Pipeline, Probabilite) : le risque de regression sur du code
 * deja livre et teste depasse le gain d'une unification immediate.
 * CONSEQUENCE ASSUMEE ET SIGNALEE AU RAPPORT DE LIVRAISON, PAS ABSORBEE :
 * la formule ci-dessous est une COPIE A LA LETTRE de DetermineScorePerime::
 * scoreEstPerime() (meme critere, meme source Carbon::now()), et non un
 * appel a elle — la cinquieme occurrence de la regle en deux exemplaires
 * qu'ADR-L1-12 nomme, ici temporairement acceptee plutot que reportee sous
 * silence. Un addendum ARCHI-L7 doit trancher qui, du trait ou de ce
 * service, absorbe l'autre.
 *
 * CRITERE, RECOPIE A LA LETTRE DE DetermineScorePerime::scoreEstPerime() :
 * « derniere evaluation plus ancienne que delai_score_perime_jours
 * (parametre de la filiale), OU jamais evaluee ».
 *
 * FORME GROUPEE POUR LES TABLEAUX DE BORD DE L7d : compterDansPipeline()
 * rend UN COMPTE PAR UNE SEULE REQUETE SQL (NOT EXISTS sur une evaluation
 * posterieure au seuil), jamais une boucle sur scoreEstPerime() par piste —
 * c'est ce qui tient l'egalite du nombre de requetes entre 5 et 500 pistes.
 */
final class ScorePerime
{
    public function __construct(private readonly ResolveurParametreFiliale $parametres) {}

    /**
     * Forme UNITAIRE, recopiee du trait : jamais utilisee en boucle sur un
     * ensemble de pistes (voir compterDansPipeline pour la forme groupee).
     *
     * @param  Carbon|string|null  $derniereDate
     */
    public function estPerime(int $filialeId, mixed $derniereDate): bool
    {
        if ($derniereDate === null) {
            return true;
        }

        $date = $derniereDate instanceof Carbon ? $derniereDate : Carbon::parse((string) $derniereDate);

        return $date->lt(Carbon::now()->subDays($this->parametres->delaiScorePerimeJours($filialeId)));
    }

    /**
     * API-L7 /pilotage/tableaux-de-bord/commercial, /responsable — COMPTE,
     * PAS LA LISTE (le drill-down passe par GET /pilotage/pipeline?
     * score_perime=, route existante de L5). UNE SEULE REQUETE SQL : une
     * piste du pipeline est comptee des qu'elle n'a AUCUNE evaluation dont
     * la date est POSTERIEURE OU EGALE au seuil (evaluation.date >= seuil).
     *
     * @param  list<int>  $pisteIds  pistes DEJA determinees comme etant au pipeline (RG-P10)
     * @return array{nombre: int, seuil_jours: int}
     */
    public function compterDansPipeline(int $filialeId, array $pisteIds): array
    {
        $seuilJours = $this->parametres->delaiScorePerimeJours($filialeId);

        if ($pisteIds === []) {
            return ['nombre' => 0, 'seuil_jours' => $seuilJours];
        }

        $seuil = Carbon::now()->subDays($seuilJours);

        $nombre = Piste::query()
            ->whereIn('id', $pisteIds)
            ->whereNotExists(function ($sous) use ($seuil): void {
                $sous->selectRaw('1')
                    ->from('pilotage.evaluation')
                    ->whereColumn('pilotage.evaluation.piste_id', 'core.piste.id')
                    ->where('pilotage.evaluation.date', '>=', $seuil);
            })
            ->count();

        return ['nombre' => $nombre, 'seuil_jours' => $seuilJours];
    }

    /**
     * API-L7 /pilotage/tableaux-de-bord/responsable — FORME GROUPEE PAR
     * PORTEUR, UNE SEULE REQUETE (GROUP BY porteur_id), jamais un appel par
     * membre de l'equipe (« une requete par commercial serait le N+1 que le
     * seuil d'egalite rejette »).
     *
     * @param  list<int>  $pisteIds  pistes DEJA determinees comme etant au pipeline (RG-P10)
     * @return array{par_porteur: array<int, int>, seuil_jours: int}
     */
    public function compterParPorteur(int $filialeId, array $pisteIds): array
    {
        $seuilJours = $this->parametres->delaiScorePerimeJours($filialeId);

        if ($pisteIds === []) {
            return ['par_porteur' => [], 'seuil_jours' => $seuilJours];
        }

        $seuil = Carbon::now()->subDays($seuilJours);

        $lignes = Piste::query()
            ->whereIn('id', $pisteIds)
            ->whereNotExists(function ($sous) use ($seuil): void {
                $sous->selectRaw('1')
                    ->from('pilotage.evaluation')
                    ->whereColumn('pilotage.evaluation.piste_id', 'core.piste.id')
                    ->where('pilotage.evaluation.date', '>=', $seuil);
            })
            ->selectRaw('porteur_id, count(*) as nombre')
            ->groupBy('porteur_id')
            ->toBase()
            ->get();

        $parPorteur = [];

        foreach ($lignes as $ligne) {
            $parPorteur[(int) $ligne->porteur_id] = (int) $ligne->nombre;
        }

        return ['par_porteur' => $parPorteur, 'seuil_jours' => $seuilJours];
    }
}
