<?php

namespace Modules\Pilotage\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Pilotage\Http\Controllers\Concerns\ResoutJeuHypotheses;
use Modules\Pilotage\Http\Resources\SuiviPeriodeResource;
use Modules\Pilotage\Models\CascadeCalculee;
use Modules\Pilotage\Models\SuiviPeriode;
use Modules\Pilotage\Services\CalculRythme;
use Modules\Pilotage\Services\CycleVieJeuHypotheses;

/**
 * API-L6 tag « Suivi de periode » — GET /pilotage/suivi-periode
 * (EF-P7.3 a EF-P7.7, RG-P15 a RG-P17, ADR-L6-03, ADR-L6-06, ADR-L6-07).
 * AUTORISATION PAR DELEGATION : il n'existe PAS de SuiviPeriodePolicy — le
 * jeu est resolu AVANT toute lecture, puis authorize('view', $jeu).
 *
 * BUDGET : au plus 16 requetes (seuil corrige le 23/09/2026, ARCHI-L6),
 * IDENTIQUE pour 3 et 24 mois — AUCUNE requete n'est emise par mois : la
 * ligne de suivi_periode de TOUS les mois est lue EN UNE FOIS, les onze
 * grandeurs derivees se calculent ensuite en memoire
 * (Modules\Pilotage\Http\Resources\SuiviPeriodeResource).
 */
class SuiviPeriodeController extends ControllerAbstrait
{
    use ResoutJeuHypotheses;

    public function __construct(
        private readonly CalculRythme $calculRythme,
        private readonly ResolveurParametreFiliale $parametres,
        private readonly CycleVieJeuHypotheses $cycleVie,
    ) {}

    /**
     * docs/api.md ligne 143 — GET /pilotage/suivi-periode ?jeu_id.
     */
    public function show(Request $request): JsonResponse
    {
        $donnees = $request->validate([
            'jeu_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $jeu = $this->resoudreJeuPourLecture($this->cycleVie, $donnees['jeu_id'] ?? null);

        $this->authorize('view', $jeu);

        $jeu->loadMissing('repartitionMensuelle');

        $totalCascade = CascadeCalculee::query()
            ->where('jeu_id', $jeu->getKey())
            ->whereNull('ligne_offre_id')
            ->first();

        $suiviParMois = SuiviPeriode::query()
            ->where('jeu_id', $jeu->getKey())
            ->get()
            ->keyBy(static fn (SuiviPeriode $ligne): string => $ligne->mois->toDateString());

        $seuilEcartAlertePct = $this->parametres->seuilEcartAlertePct($jeu->filiale_id);

        return (new SuiviPeriodeResource([
            'jeu' => $jeu,
            'repartitionMensuelle' => $jeu->repartitionMensuelle,
            'totalCascade' => $totalCascade,
            'suiviParMois' => $suiviParMois,
            'seuilEcartAlertePct' => $seuilEcartAlertePct,
            'calculRythme' => $this->calculRythme,
        ]))->response();
    }
}
