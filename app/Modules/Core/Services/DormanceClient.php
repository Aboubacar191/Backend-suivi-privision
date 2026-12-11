<?php

namespace Modules\Core\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Tiers;

/**
 * RG-26, EF-4.6 — orchestre la bascule automatique Client -> Ancien client
 * (Core\Services\TransitionStatutTiers::basculerAncienClient()), FILIALE PAR
 * FILIALE : le delai (delai_client_ancien_mois) est un parametre PAR
 * FILIALE, jamais code en dur (meme discipline que Core\Contracts\
 * ResolveurParametreFiliale).
 *
 * DATE DE REFERENCE retenue pour « depuis N mois » : la date de la DERNIERE
 * piste de ce tiers marquee 'gagnee' (core_historique_statut_piste,
 * nouveau_statut = 'gagnee') ; a defaut (aucune piste gagnee historisee —
 * cas d'un client repris par import, RG-25 § ADR-L2-04 point 7, qui n'exige
 * aucun dossier de facturation a l'entree), tiers.converti_at. Un tiers sans
 * AUCUNE des deux dates n'est JAMAIS bascule : on ne suppose pas une
 * inactivite que rien ne prouve.
 *
 * SANS UTILISATEUR AUTHENTIFIE, TOUTES LES FILIALES PARCOURUES
 * EXPLICITEMENT : le Global Scope Modules\Core\Models\Scopes\
 * FiltragePerimetreFiliale ne filtre rien en contexte console (meme
 * mecanisme que Modules\Pilotage\Jobs\CalculerSuiviPeriode, ADR-L6-07) —
 * c'est CETTE boucle, filiale par filiale, qui cloisonne le delai lu.
 */
final class DormanceClient
{
    public function __construct(
        private readonly TransitionStatutTiers $transitions,
        private readonly ResolveurParametreFiliale $parametres,
    ) {}

    public function basculerTousLesEligibles(Carbon $reference): int
    {
        $debut = microtime(true);
        $compte = 0;

        Filiale::query()->pluck('id')->each(function (int $filialeId) use ($reference, &$compte): void {
            $compte += $this->basculerPourFiliale($filialeId, $reference);
        });

        $dureeMs = (int) ((microtime(true) - $debut) * 1000);

        Log::info('core_tiers.bascule_ancien_client_automatique', [
            'volume_bascule' => $compte,
            'reference' => $reference->toDateString(),
            'duree_ms' => $dureeMs,
        ]);

        return $compte;
    }

    private function basculerPourFiliale(int $filialeId, Carbon $reference): int
    {
        $borne = $reference->copy()->subMonths($this->parametres->delaiClientAncienMois($filialeId));

        $dernieresGagnees = DB::table('core_historique_statut_piste as h')
            ->join('core_piste as p', 'p.id', '=', 'h.piste_id')
            ->where('p.filiale_id', $filialeId)
            ->where('h.nouveau_statut', 'gagnee')
            ->groupBy('p.tiers_id')
            ->selectRaw('p.tiers_id as tiers_id, max(h.date) as derniere_gagnee')
            ->pluck('derniere_gagnee', 'tiers_id');

        $compte = 0;

        Tiers::query()
            ->where('filiale_id', $filialeId)
            ->where('statut', 'client')
            ->each(function (Tiers $tiers) use ($dernieresGagnees, $borne, &$compte): void {
                $derniereGagnee = $dernieresGagnees->get($tiers->getKey());
                $dateReference = $derniereGagnee !== null ? Carbon::parse($derniereGagnee) : $tiers->converti_at;

                if ($dateReference !== null && $dateReference->lt($borne)) {
                    $this->transitions->basculerAncienClient($tiers);
                    $compte++;
                }
            });

        return $compte;
    }
}
