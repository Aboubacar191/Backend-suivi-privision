<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Modules\Pilotage\Models\CascadeCalculee;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\RepartitionMensuelle;
use Modules\Pilotage\Models\SuiviPeriode;
use Modules\Pilotage\Services\CalculCascade;
use Modules\Pilotage\Services\CalculRythme;

/**
 * API-L6 components.schemas.SuiviPeriode — GET /pilotage/suivi-periode
 * (EF-P7.3 a EF-P7.7, RG-P15 a RG-P17, ADR-L6-03, ADR-L6-06). TOUT EST
 * DERIVE A LA LECTURE SAUF pilotage.suivi_periode ELLE-MEME (snapshot
 * persiste par la tache planifiee) : requis mensuel, rythme, degradation,
 * ecarts et leurs alertes n'ont AUCUNE colonne.
 *
 * NULL DIT « JE NE SAIS PAS », JAMAIS « ZERO » : un mois sans ligne de
 * suivi_periode rend realise = null, statut = null, calcule_at = null —
 * jamais des zeros qui feraient croire a un echec.
 *
 * AUCUNE ALERTE N'EST EMISE (ADR-L6-06) : 'alerte_ecart' et 'degradation'
 * sont des ETATS A LIRE, jamais la trace d'un message envoye.
 *
 * $resource EST UN TABLEAU ASSOCIATIF :
 *   jeu: JeuHypotheses, repartitionMensuelle: Collection<RepartitionMensuelle>
 *   (triee par mois), totalCascade: CascadeCalculee|null,
 *   suiviParMois: Collection<string, SuiviPeriode> (cle = mois ISO),
 *   seuilEcartAlertePct: string (chaine brute '10'…, non convertie),
 *   calculRythme: Pilotage\Services\CalculRythme (deja livre, jamais
 *   reecrit ; injecte par le controleur, jamais resolu ici via app()).
 */
class SuiviPeriodeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var JeuHypotheses $jeu */
        $jeu = $this->resource['jeu'];
        /** @var Collection<int, RepartitionMensuelle> $repartitionMensuelle */
        $repartitionMensuelle = $this->resource['repartitionMensuelle'];
        /** @var CascadeCalculee|null $totalCascade */
        $totalCascade = $this->resource['totalCascade'];
        /** @var Collection<string, SuiviPeriode> $suiviParMois */
        $suiviParMois = $this->resource['suiviParMois'];
        $seuilE4 = CalculCascade::convertirPourcentageEnDixMilliemes((string) $this->resource['seuilEcartAlertePct']);
        $seuilTexte = self::chaineQuatreDecimales($seuilE4);

        $mois = $this->construireMois($repartitionMensuelle, $totalCascade, $suiviParMois, $seuilE4, $seuilTexte);

        $cumulRealise = $this->cumulRealise($mois);
        /** @var CalculRythme $calculRythme */
        $calculRythme = $this->resource['calculRythme'];
        $rythme = $this->rythme($jeu, $totalCascade, $cumulRealise, $calculRythme);
        $statutCourant = $this->statutCourant($mois);
        $alerteEcart = collect($mois)->contains(static fn (array $m): bool => $m['alerte_ecart']);

        return [
            'jeu' => new JeuHypothesesResource($jeu),
            'cascade_totaux' => [
                'objectif_ligne' => $totalCascade === null ? 0 : $totalCascade->objectif_ligne,
                'affaires' => $totalCascade === null ? 0 : $totalCascade->affaires,
                'offres' => $totalCascade === null ? 0 : $totalCascade->offres,
                'pipeline_requis' => $totalCascade === null ? 0 : $totalCascade->pipeline_requis,
                'rdv_requis' => $totalCascade === null ? 0 : $totalCascade->rdv_requis,
                'pistes_requises' => $totalCascade === null ? 0 : $totalCascade->pistes_requises,
            ],
            'cumul_realise' => $cumulRealise,
            'rythme' => $rythme,
            'statut_courant' => $statutCourant,
            'alerte_ecart' => $alerteEcart,
            'seuil_ecart' => $seuilTexte,
            'mois' => $mois,
        ];
    }

    /**
     * @param  Collection<int, RepartitionMensuelle>  $repartitionMensuelle
     * @param  Collection<string, SuiviPeriode>  $suiviParMois
     * @return list<array<string, mixed>>
     */
    private function construireMois(Collection $repartitionMensuelle, ?CascadeCalculee $totalCascade, Collection $suiviParMois, int $seuilE4, string $seuilTexte): array
    {
        $lignes = [];
        $statutPrecedent = null;

        foreach ($repartitionMensuelle->sortBy(static fn (RepartitionMensuelle $r) => $r->mois->toDateString())->values() as $ligneMois) {
            $moisIso = $ligneMois->mois->toDateString();
            $poidsE4 = CalculCascade::enDixMilliemes($ligneMois->poids);
            $requis = $this->requisMensuel($totalCascade, $poidsE4);
            $suivi = $suiviParMois->get($moisIso);

            $realise = $suivi === null ? null : [
                'ca_signe' => $suivi->ca_signe,
                'affaires' => $suivi->affaires,
                'offres_emises' => $suivi->offres_emises,
                'rdv_effectues' => $suivi->rdv_effectues,
                'pistes_qualifiees' => $suivi->pistes_qualifiees,
                'pipeline_brut' => $suivi->pipeline_brut,
                'pipeline_pondere' => $suivi->pipeline_pondere,
            ];

            $statut = $suivi?->statut;
            $ecarts = $this->ecartsMensuels($requis, $realise, $seuilE4, $seuilTexte);
            $alerteEcart = collect($ecarts)->contains(static fn (array $e): bool => $e['alerte']);
            $degradation = $statutPrecedent !== null && $statut !== null
                && self::rangStatut($statut) > self::rangStatut($statutPrecedent);

            $lignes[] = [
                'mois' => $moisIso,
                'poids' => $ligneMois->poids,
                'requis' => $requis,
                'realise' => $realise,
                'statut' => $statut,
                'statut_mois_precedent' => $statutPrecedent,
                'degradation' => $degradation,
                'alerte_ecart' => $alerteEcart,
                'ecarts' => $ecarts,
                'calcule_at' => $suivi?->calcule_at?->toJSON(),
                'snapshot_tardif' => $suivi === null ? null : $suivi->calcule_at->greaterThan($ligneMois->mois->copy()->endOfMonth()),
            ];

            $statutPrecedent = $statut ?? $statutPrecedent;
        }

        return $lignes;
    }

    /**
     * @return array<string, int>
     */
    private function requisMensuel(?CascadeCalculee $totalCascade, int $poidsE4): array
    {
        if ($totalCascade === null) {
            return ['objectif_ca' => 0, 'affaires' => 0, 'offres_emises' => 0, 'rdv_effectues' => 0, 'pistes_qualifiees' => 0];
        }

        return [
            'objectif_ca' => CalculCascade::demiSup($totalCascade->objectif_ligne * $poidsE4, 10000),
            'affaires' => CalculCascade::ceilDiv($totalCascade->affaires * $poidsE4, 10000),
            'offres_emises' => CalculCascade::ceilDiv($totalCascade->offres * $poidsE4, 10000),
            'rdv_effectues' => CalculCascade::ceilDiv($totalCascade->rdv_requis * $poidsE4, 10000),
            'pistes_qualifiees' => CalculCascade::ceilDiv($totalCascade->pistes_requises * $poidsE4, 10000),
        ];
    }

    /**
     * EF-P7.7 — CINQ grandeurs de FLUX, DANS CET ORDRE. alerte = ecart
     * DEFAVORABLE (realise < requis) ET |ecart_relatif| > seuil, STRICT.
     *
     * @param  array<string, int>  $requis
     * @param  array<string, int>|null  $realise
     * @return list<array<string, mixed>>
     */
    private function ecartsMensuels(array $requis, ?array $realise, int $seuilE4, string $seuilTexte): array
    {
        $grandeurs = ['ca_signe', 'affaires', 'offres_emises', 'rdv_effectues', 'pistes_qualifiees'];

        return array_map(function (string $grandeur) use ($requis, $realise, $seuilE4, $seuilTexte): array {
            $requisGrandeur = $grandeur === 'ca_signe' ? $requis['objectif_ca'] : $requis[$grandeur];
            $realiseGrandeur = $realise[$grandeur] ?? null;

            if ($realiseGrandeur === null) {
                return [
                    'grandeur' => $grandeur,
                    'requis' => $requisGrandeur,
                    'realise' => null,
                    'ecart_absolu' => null,
                    'ecart_relatif' => null,
                    'seuil' => $seuilTexte,
                    'alerte' => false,
                ];
            }

            $ecartAbsolu = $realiseGrandeur - $requisGrandeur;

            if ($requisGrandeur === 0) {
                return [
                    'grandeur' => $grandeur,
                    'requis' => $requisGrandeur,
                    'realise' => $realiseGrandeur,
                    'ecart_absolu' => $ecartAbsolu,
                    'ecart_relatif' => null,
                    'seuil' => $seuilTexte,
                    'alerte' => false,
                ];
            }

            $magnitudeE4 = CalculCascade::demiSup(abs($ecartAbsolu) * 10000, $requisGrandeur);
            $defavorable = $ecartAbsolu < 0;
            $signe = $defavorable ? '-' : '';

            return [
                'grandeur' => $grandeur,
                'requis' => $requisGrandeur,
                'realise' => $realiseGrandeur,
                'ecart_absolu' => $ecartAbsolu,
                'ecart_relatif' => $signe.self::chaineQuatreDecimales($magnitudeE4),
                'seuil' => $seuilTexte,
                'alerte' => $defavorable && $magnitudeE4 > $seuilE4,
            ];
        }, $grandeurs);
    }

    /**
     * @param  list<array<string, mixed>>  $mois
     * @return array<string, mixed>
     */
    private function cumulRealise(array $mois): array
    {
        $cumul = ['ca_signe' => 0, 'affaires' => 0, 'offres_emises' => 0, 'rdv_effectues' => 0, 'pistes_qualifiees' => 0];
        $pipelineBrut = null;
        $pipelinePondere = null;
        $pipelineMois = null;
        $moisInstantanes = 0;

        foreach ($mois as $ligne) {
            if ($ligne['realise'] === null) {
                continue;
            }

            $moisInstantanes++;

            foreach (['ca_signe', 'affaires', 'offres_emises', 'rdv_effectues', 'pistes_qualifiees'] as $flux) {
                $cumul[$flux] += $ligne['realise'][$flux];
            }

            // STOCK, PAS UN FLUX : la valeur du DERNIER mois instantane,
            // jamais une somme (ADR-L6-03) — les mois etant deja tries par
            // ordre croissant, le dernier ecrasement gagne.
            $pipelineBrut = $ligne['realise']['pipeline_brut'];
            $pipelinePondere = $ligne['realise']['pipeline_pondere'];
            $pipelineMois = $ligne['mois'];
        }

        return [
            ...$cumul,
            'pipeline_brut' => $pipelineBrut,
            'pipeline_pondere' => $pipelinePondere,
            'pipeline_mois' => $pipelineMois,
            'mois_instantanes' => $moisInstantanes,
        ];
    }

    /**
     * RG-P16, docs/calculs.md § 5 — rythme(volume) = ceilDiv(requis_total -
     * realise_a_date, moisRestants). requis_total DE ca_signe EST
     * jeu.objectif_ca (MEME GRANDEUR QU'EvaluateurStatut::evaluer(), jamais
     * total_cascade.objectif_ligne) ; requis_total DES QUATRE VOLUMES vient
     * des totaux de cascade_calculee.
     *
     * @param  array<string, mixed>  $cumulRealise
     * @return array<string, int>
     */
    private function rythme(JeuHypotheses $jeu, ?CascadeCalculee $totalCascade, array $cumulRealise, CalculRythme $calcul): array
    {
        $requisTotaux = [
            'ca_signe' => $jeu->objectif_ca,
            'affaires' => $totalCascade === null ? 0 : $totalCascade->affaires,
            'offres_emises' => $totalCascade === null ? 0 : $totalCascade->offres,
            'rdv_effectues' => $totalCascade === null ? 0 : $totalCascade->rdv_requis,
            'pistes_qualifiees' => $totalCascade === null ? 0 : $totalCascade->pistes_requises,
        ];

        $rythme = ['mois_restants' => null];

        foreach ($requisTotaux as $grandeur => $requisTotal) {
            $rythme[$grandeur] = $calcul->rythme($requisTotal, (int) $cumulRealise[$grandeur], $jeu->date_fin);
        }

        // mois_restants n'est pas rendu directement par CalculRythme::rythme() :
        // meme regle (minimum 1) reproduite ici pour l'exposer telle quelle.
        $rythme['mois_restants'] = max(1, (int) Carbon::now()->startOfDay()->diffInMonths($jeu->date_fin->copy()->startOfDay(), false));

        return $rythme;
    }

    /**
     * @param  list<array<string, mixed>>  $mois
     */
    private function statutCourant(array $mois): ?string
    {
        $moisInstantanes = array_values(array_filter($mois, static fn (array $m): bool => $m['statut'] !== null));

        if ($moisInstantanes === []) {
            return null;
        }

        return end($moisInstantanes)['statut'];
    }

    private static function rangStatut(string $statut): int
    {
        return match ($statut) {
            'securise' => 0,
            'vigilance' => 1,
            'risque' => 2,
            default => -1,
        };
    }

    private static function chaineQuatreDecimales(int $dixMillemes): string
    {
        return sprintf('%d.%04d', intdiv($dixMillemes, 10000), $dixMillemes % 10000);
    }
}
