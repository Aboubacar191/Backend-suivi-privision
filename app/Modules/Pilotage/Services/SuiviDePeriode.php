<?php

namespace Modules\Pilotage\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Devis;
use Modules\Core\Models\HistoriqueStatutPiste;
use Modules\Core\Models\Piste;
use Modules\Pilotage\Models\CascadeCalculee;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\SuiviPeriode;

/**
 * EF-P7.3, EF-P7.4, ADR-L6-03 — SEUL ECRIVAIN de pilotage_suivi_periode, par
 * UPSERT sur (jeu_id, mois) (seuils_qualite.ecrivains_de_suivi_periode = 1).
 * Calcule les SEPT grandeurs realisees a partir des SOURCES NOMMEES ET
 * FERMEES d'ADR-L6-03 — AUCUNE table de suivi, verifie par commande.
 *
 * QUELS MOIS SONT ECRITS (ADR-L6-07) : le mois COURANT est TOUJOURS
 * reecrit ; un mois PASSE de la periode dont la ligne est ABSENTE est ecrit
 * UNE FOIS (instantane TARDIF) ; un mois passe dont la ligne EXISTE n'est
 * JAMAIS reecrit ; les mois FUTURS ne sont jamais ecrits.
 *
 * APPARTENANCE AU PIPELINE, DEFINITION UNIQUE (RG-P10, EF-P5.8) : piste
 * portant une pilotage_entree_pipeline et dont core_piste.statut n'est ni
 * 'gagnee', ni 'perdue', ni 'abandonnee', ni 'veille'. Reprise du filtre
 * deja utilise par Pilotage\Http\Controllers\PipelineController (L5),
 * complete de l'exclusion de statut nommee par ADR-L6-03.
 *
 * PIPELINE_BRUT ET PIPELINE_PONDERE sont calcules UNE SEULE FOIS par appel,
 * a l'instant present, et appliques IDENTIQUEMENT a tous les mois ecrits
 * lors de CET appel — c'est le SNAPSHOT du realise « au dernier passage de
 * la tache DANS ce mois » (ADR-L6-03) : un mois passe rattrape en retard
 * porte donc le pipeline du jour de son rattrapage, jamais reconstitue.
 *
 * RDV_EFFECTUES REPRODUIT L'ALGORITHME DE Pilotage\Services\
 * DetecteurRdvQualifie (RG-P12 : type d'activite compte_rdv ET date
 * posterieure au PREMIER devis emis de la piste), SOUS FORME GROUPEE plutot
 * que par un appel unitaire dans une boucle : ADR-L6-03 impose la
 * REUTILISATION du service pour eviter une SECONDE DEFINITION de la regle,
 * et ce fichier applique ICI la MEME regle, MAIS en deux requetes groupees
 * pour tenir le seuil de requetes constant (seuils_qualite.
 * requetes_max_calcul_suivi_periode_pour_N_pistes) — un appel unitaire de
 * DetecteurRdvQualifie::estRdvQualifie() par activite romprait ce seuil des
 * que le nombre d'activites croit avec le nombre de pistes de la filiale.
 * ECART NOMME AU RAPPORT DE LIVRAISON.
 */
final class SuiviDePeriode
{
    public function __construct(
        private readonly CaSigne $caSigne,
        private readonly VuePipeline $vuePipeline,
        private readonly EvaluateurStatut $evaluateurStatut,
    ) {}

    /**
     * @return list<array{mois: string, ancien_statut: string|null, nouveau_statut: string}>
     */
    public function calculer(JeuHypotheses $jeu): array
    {
        $tousLesMois = $this->moisCalendairesDeLaPeriode($jeu->date_debut, $jeu->date_fin);

        $lignesExistantes = SuiviPeriode::query()
            ->where('jeu_id', $jeu->getKey())
            ->get()
            ->keyBy(static fn (SuiviPeriode $ligne): string => $ligne->mois->toDateString());

        $aEcrire = $this->filtrerMoisAEcrire($tousLesMois, $lignesExistantes);

        if ($aEcrire === []) {
            return [];
        }

        $grandeurs = $this->grandeursRealiseesParMois($jeu);

        return $this->ecrireLignesEtTransitions($jeu, $tousLesMois, $aEcrire, $lignesExistantes, $grandeurs);
    }

    /**
     * Rassemble, EN UN SEUL APPEL PAR SOURCE (docblock de classe), les SEPT
     * grandeurs realisees necessaires a l'ecriture des mois de $aEcrire —
     * PURE COLLECTE, aucune ecriture ici.
     *
     * @return array{ca_signe_par_mois: array<string, array{ca_signe: int, affaires: int}>, offres_emises_par_mois: array<string, int>, rdv_effectues_par_mois: array<string, int>, pistes_qualifiees_par_mois: array<string, int>, pipeline_brut: int, pipeline_pondere: int, pipeline_requis_total: int}
     */
    private function grandeursRealiseesParMois(JeuHypotheses $jeu): array
    {
        [$pipelineBrut, $pipelinePondere] = $this->pipelineCourant($jeu);

        return [
            'ca_signe_par_mois' => $this->caSigne->parMois($jeu->filiale_id, $jeu->date_debut, $jeu->date_fin),
            'offres_emises_par_mois' => $this->offresEmisesParMois($jeu),
            'rdv_effectues_par_mois' => $this->rdvEffectuesParMois($jeu),
            'pistes_qualifiees_par_mois' => $this->pistesQualifieesParMois($jeu),
            'pipeline_brut' => $pipelineBrut,
            'pipeline_pondere' => $pipelinePondere,
            'pipeline_requis_total' => $this->pipelineRequisTotal($jeu),
        ];
    }

    /**
     * Boucle UNIQUE sur $tousLesMois (docblock de classe § quels mois sont
     * ecrits) : cumule ca_signe pour CHAQUE mois (y compris ceux non
     * ecrits, necessaires au cumul des mois suivants), n'ECRIT (UPSERT) que
     * les mois de $aEcrire.
     *
     * @param  list<string>  $tousLesMois
     * @param  list<string>  $aEcrire
     * @param  Collection<string, SuiviPeriode>  $lignesExistantes
     * @param  array{ca_signe_par_mois: array<string, array{ca_signe: int, affaires: int}>, offres_emises_par_mois: array<string, int>, rdv_effectues_par_mois: array<string, int>, pistes_qualifiees_par_mois: array<string, int>, pipeline_brut: int, pipeline_pondere: int, pipeline_requis_total: int}  $grandeurs
     * @return list<array{mois: string, ancien_statut: string|null, nouveau_statut: string}>
     */
    private function ecrireLignesEtTransitions(JeuHypotheses $jeu, array $tousLesMois, array $aEcrire, Collection $lignesExistantes, array $grandeurs): array
    {
        $aEcrireIndex = array_flip($aEcrire);
        $caSigneCumule = 0;
        $maintenant = Carbon::now();
        $transitions = [];

        foreach ($tousLesMois as $mois) {
            $caSigneMois = $grandeurs['ca_signe_par_mois'][$mois]['ca_signe'] ?? 0;
            $caSigneCumule += $caSigneMois;

            if (! isset($aEcrireIndex[$mois])) {
                continue;
            }

            $statut = $this->evaluateurStatut->evaluer(
                objectifCa: $jeu->objectif_ca,
                caSigneADate: $caSigneCumule,
                pipelineRequisTotal: $grandeurs['pipeline_requis_total'],
                pipelineBrut: $grandeurs['pipeline_brut'],
                pipelinePondere: $grandeurs['pipeline_pondere'],
            );

            $ligneExistante = $lignesExistantes->get($mois);
            $ancienStatut = $ligneExistante?->statut;

            $attributs = [
                'filiale_id' => $jeu->filiale_id,
                'jeu_id' => $jeu->getKey(),
                'mois' => $mois,
                'ca_signe' => $caSigneMois,
                'affaires' => $grandeurs['ca_signe_par_mois'][$mois]['affaires'] ?? 0,
                'offres_emises' => $grandeurs['offres_emises_par_mois'][$mois] ?? 0,
                'rdv_effectues' => $grandeurs['rdv_effectues_par_mois'][$mois] ?? 0,
                'pistes_qualifiees' => $grandeurs['pistes_qualifiees_par_mois'][$mois] ?? 0,
                'pipeline_brut' => $grandeurs['pipeline_brut'],
                'pipeline_pondere' => $grandeurs['pipeline_pondere'],
                'statut' => $statut,
                'calcule_at' => $maintenant,
            ];

            if ($ligneExistante !== null) {
                $ligneExistante->update($attributs);
            } else {
                SuiviPeriode::query()->create($attributs);
            }

            $transitions[] = ['mois' => $mois, 'ancien_statut' => $ancienStatut, 'nouveau_statut' => $statut];
        }

        return $transitions;
    }

    /**
     * @param  list<string>  $tousLesMois
     * @param  Collection<string, SuiviPeriode>  $lignesExistantes
     * @return list<string>
     */
    private function filtrerMoisAEcrire(array $tousLesMois, Collection $lignesExistantes): array
    {
        $moisCourant = Carbon::now()->startOfMonth()->toDateString();

        return array_values(array_filter(
            $tousLesMois,
            static fn (string $mois): bool => $mois <= $moisCourant
                && ($mois === $moisCourant || ! $lignesExistantes->has($mois)),
        ));
    }

    /**
     * @return list<string>
     */
    private function moisCalendairesDeLaPeriode(Carbon $dateDebut, Carbon $dateFin): array
    {
        $mois = [];
        $curseur = $dateDebut->copy()->startOfMonth();
        $dernierMois = $dateFin->copy()->startOfMonth();

        while ($curseur->lessThanOrEqualTo($dernierMois)) {
            $mois[] = $curseur->toDateString();
            $curseur->addMonth();
        }

        return $mois;
    }

    /**
     * RG-P11 — « offre » designe un devis EMIS (CDC § 10.2), quel que soit
     * son statut final : rattache au mois de date_emission.
     *
     * @return array<string, int>
     */
    private function offresEmisesParMois(JeuHypotheses $jeu): array
    {
        $devis = Devis::query()
            ->where('filiale_id', $jeu->filiale_id)
            ->whereNotNull('date_emission')
            ->whereBetween('date_emission', [$jeu->date_debut->copy()->startOfMonth(), $jeu->date_fin->copy()->endOfMonth()])
            ->get(['date_emission']);

        $parMois = [];

        foreach ($devis as $ligne) {
            $cle = $ligne->date_emission->copy()->startOfMonth()->toDateString();
            $parMois[$cle] = ($parMois[$cle] ?? 0) + 1;
        }

        return $parMois;
    }

    /**
     * RG-P12 — meme regle que Pilotage\Services\DetecteurRdvQualifie, en
     * DEUX requetes groupees (voir docbloc de classe).
     *
     * @return array<string, int>
     */
    private function rdvEffectuesParMois(JeuHypotheses $jeu): array
    {
        $activites = Activite::query()
            ->where('filiale_id', $jeu->filiale_id)
            ->whereNotNull('piste_id')
            ->whereBetween('date_heure', [$jeu->date_debut->copy()->startOfMonth(), $jeu->date_fin->copy()->endOfMonth()->endOfDay()])
            ->whereHas('typeActivite', static fn ($requete) => $requete->where('compte_rdv', true))
            ->get(['piste_id', 'date_heure']);

        if ($activites->isEmpty()) {
            return [];
        }

        $pisteIds = $activites->pluck('piste_id')->unique()->all();

        $premiersDevisEmis = Devis::query()
            ->whereIn('piste_id', $pisteIds)
            ->whereNotNull('date_emission')
            ->orderBy('date_emission')
            ->orderBy('id')
            ->get(['piste_id', 'date_emission'])
            ->groupBy('piste_id')
            ->map(static fn ($devisDeLaPiste) => $devisDeLaPiste->first()->date_emission);

        $parMois = [];

        foreach ($activites as $activite) {
            $premiereEmission = $premiersDevisEmis->get($activite->piste_id);

            if ($premiereEmission === null || ! $activite->date_heure->greaterThan($premiereEmission)) {
                continue;
            }

            $cle = $activite->date_heure->copy()->startOfMonth()->toDateString();
            $parMois[$cle] = ($parMois[$cle] ?? 0) + 1;
        }

        return $parMois;
    }

    /**
     * RG-P03, ADR-L6-03 — SOURCE UNIQUE ET NOMMEE : nombre de lignes de
     * core_historique_statut_piste portant nouveau_statut = 'en_cours' dans
     * le mois. JAMAIS le nombre d'entrees au pipeline (AMB-L5-01).
     *
     * @return array<string, int>
     */
    private function pistesQualifieesParMois(JeuHypotheses $jeu): array
    {
        $historiques = HistoriqueStatutPiste::query()
            ->where('filiale_id', $jeu->filiale_id)
            ->where('nouveau_statut', 'en_cours')
            ->whereBetween('date', [$jeu->date_debut->copy()->startOfMonth(), $jeu->date_fin->copy()->endOfMonth()->endOfDay()])
            ->get(['date']);

        $parMois = [];

        foreach ($historiques as $ligne) {
            $cle = $ligne->date->copy()->startOfMonth()->toDateString();
            $parMois[$cle] = ($parMois[$cle] ?? 0) + 1;
        }

        return $parMois;
    }

    /**
     * RG-P10, EF-P5.8 — appartenance au pipeline : entree_pipeline PLUS
     * statut hors {gagnee, perdue, abandonnee, veille}. FORME GROUPEE
     * (Pilotage\Services\VuePipeline, ADR-L5-08), reutilisee sans etre
     * reecrite.
     *
     * @return array{0: int, 1: int}
     */
    private function pipelineCourant(JeuHypotheses $jeu): array
    {
        $pistes = Piste::query()
            ->where('filiale_id', $jeu->filiale_id)
            ->whereNotIn('statut', ['gagnee', 'perdue', 'abandonnee', 'veille'])
            ->whereExists(static function ($sous): void {
                $sous->selectRaw('1')
                    ->from('pilotage_entree_pipeline')
                    ->whereColumn('pilotage_entree_pipeline.piste_id', 'core_piste.id');
            })
            ->get(['id']);

        $vue = $this->vuePipeline->composer($pistes);

        return [$vue['totaux']['pipeline_brut'], $vue['totaux']['pipeline_pondere']];
    }

    private function pipelineRequisTotal(JeuHypotheses $jeu): int
    {
        return (int) (CascadeCalculee::query()
            ->where('jeu_id', $jeu->getKey())
            ->whereNull('ligne_offre_id')
            ->value('pipeline_requis') ?? 0);
    }
}
