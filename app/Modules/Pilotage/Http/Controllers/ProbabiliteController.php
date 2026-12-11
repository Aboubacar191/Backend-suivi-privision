<?php

namespace Modules\Pilotage\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Piste;
use Modules\Pilotage\Http\Controllers\Concerns\DeriveValeurPisteEtSource;
use Modules\Pilotage\Http\Controllers\Concerns\DetermineScorePerime;
use Modules\Pilotage\Http\Resources\DetailProbabiliteResource;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\Evaluation;
use Modules\Pilotage\Services\CalculProbabilite;
use Modules\Pilotage\Services\HistoriqueProbabilite;
use Modules\Pilotage\Services\ValeurPiste;

/**
 * API-L5 tag « Pipeline » — GET /pilotage/pistes/{id}/probabilite (RG-P08,
 * RG-P09). Controleur MINCE : LA VALEUR de la probabilite vient
 * EXCLUSIVEMENT de Pilotage\Services\CalculProbabilite::pourPiste (deja
 * livre, jamais recalculee ici). Le LABEL de la branche qui a repondu
 * ('source', 'bornage_bas_applique', 'grille_degeneree', 'progression')
 * REPRODUIT en LECTURE SEULE l'ordre de priorite deja documente par
 * l'ALGORITHME IMPOSE (API-L5, ADR-L5-01) a partir des memes objets deja
 * charges (piste, entree, derniere evaluation) — CalculProbabilite ne
 * publie QUE la valeur finale, jamais la branche prise ; sans ce miroir de
 * lecture, l'audit exige par cette route serait impossible sans reecrire
 * le service (hors perimetre de cette mission). AUCUNE probabilite n'est
 * recalculee par ce miroir : seules des comparaisons deja tranchees par
 * CalculProbabilite (piste.statut, presence d'entree, presence
 * d'evaluation, score <= score_min, 100 - score_min <= 0) sont relues.
 */
class ProbabiliteController extends ControllerAbstrait
{
    use DeriveValeurPisteEtSource;
    use DetermineScorePerime;

    public function __construct(
        private readonly CalculProbabilite $calculProbabilite,
        private readonly ValeurPiste $valeurPiste,
        private readonly ResolveurParametreFiliale $parametres,
    ) {}

    public function show(Request $request, int $id): JsonResponse
    {
        $piste = Piste::query()->findOrFail($id);

        $this->authorize('view', $this->probabiliteAccessible($piste));

        $entree = EntreePipeline::query()->with(['bareme', 'etapeBareme'])->where('piste_id', $piste->getKey())->first();
        $derniereEvaluation = $this->derniereEvaluation($piste);

        $detail = $this->composerDetail($piste, $entree, $derniereEvaluation);

        return (new DetailProbabiliteResource($detail))->response();
    }

    private function derniereEvaluation(Piste $piste): ?Evaluation
    {
        return Evaluation::query()
            ->where('piste_id', $piste->getKey())
            ->with(['grille', 'auteur', 'activiteDeclenchante', 'details.critere', 'details.option'])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function composerDetail(Piste $piste, ?EntreePipeline $entree, ?Evaluation $derniereEvaluation): array
    {
        $probabilite = $this->calculProbabilite->pourPiste($piste->getKey());

        [$source, $progression, $bornageBas, $grilleDegeneree, $scoreMin] = $this->determinerSource($piste, $entree, $derniereEvaluation);

        [$valeurPiste, $sourceValeur] = $this->valeurEtSourcePourPiste($this->valeurPiste, $piste->getKey());

        $caPondere = ($probabilite === null || $valeurPiste === null)
            ? null
            : HistoriqueProbabilite::caPondere($valeurPiste, $probabilite);

        return [
            'piste_id' => $piste->getKey(),
            'statut_piste' => $piste->statut,
            'au_pipeline' => $entree !== null,
            'probabilite' => $probabilite,
            'source' => $source,
            'probabilite_base' => $entree?->probabilite_base,
            'plafond' => $entree?->plafond,
            'base_corrigee' => $entree?->corrige_par !== null,
            'motif_correction' => $entree?->motif_correction,
            'bareme' => $entree?->bareme,
            'etape' => $entree?->etapeBareme,
            'concurrence_a_entree' => $entree?->concurrence_a_entree,
            'derniere_evaluation' => $derniereEvaluation,
            'score' => $derniereEvaluation?->score,
            'score_min' => $scoreMin,
            'progression' => $progression,
            'bornage_bas_applique' => $bornageBas,
            'grille_degeneree' => $grilleDegeneree,
            'valeur_piste' => $valeurPiste,
            'source_valeur' => $sourceValeur,
            'ca_pondere' => $caPondere,
            'score_perime' => $this->scoreEstPerime($this->parametres, $piste->filiale_id, $derniereEvaluation?->date),
            'delai_score_perime_jours' => $this->delaiScorePerimeJours($this->parametres, $piste->filiale_id),
            'rdv_qualifies' => $this->compterRdvQualifies($piste->getKey()),
        ];
    }

    /**
     * AJOUTE (ex-absent, 5e KPI "RDV qualifies" signale dans le rapport de
     * livraison precedent) — decision utilisateur du 2026-10-01. SOURCE
     * core UNIQUEMENT (meme principe que TableauDeBord::realisesCoreParCommercial,
     * aucune table de suivi) : core_activite dont le type_activite.compte_rdv
     * est vrai (RG-P12), pour CETTE piste precisement (core_activite.piste_id).
     * Compte TOTAL depuis l'entree, pas borne a un mois — contrairement au
     * "realise_mois_courant" de L7 (grandeur differente, meme source).
     */
    private function compterRdvQualifies(int $pisteId): int
    {
        return Activite::query()
            ->where('piste_id', $pisteId)
            ->whereHas('typeActivite', fn ($q) => $q->where('compte_rdv', true))
            ->count();
    }

    /**
     * EntreePipelinePolicy::view — meme droit que la vue de l'entree,
     * derive de la piste (ADR-L5-07). Instance NON PERSISTEE : la Policy
     * n'a besoin ni d'une ligne reelle, ni d'une requete supplementaire.
     */
    private function probabiliteAccessible(Piste $piste): EntreePipeline
    {
        $entree = new EntreePipeline(['piste_id' => $piste->getKey(), 'filiale_id' => $piste->filiale_id]);
        $entree->setRelation('piste', $piste);

        return $entree;
    }

    /**
     * ORDRE DE PRIORITE IMPOSE, reproduit tel quel (API-L5) : (1) le statut
     * PRIME — gagnee -> 1.0000, perdue/abandonnee -> 0.0000 ; (2) pas
     * d'entree -> hors_pipeline ; (3) pas d'evaluation -> base_sans_evaluation ;
     * (4) sinon progression, avec bornage bas si score <= score_min et repli
     * sur le plafond si la grille est degeneree.
     *
     * @return array{0: string, 1: ?string, 2: bool, 3: bool, 4: ?int}
     */
    private function determinerSource(Piste $piste, ?EntreePipeline $entree, ?Evaluation $derniereEvaluation): array
    {
        if ($piste->statut === 'gagnee') {
            return ['statut_gagnee', null, false, false, null];
        }

        if ($piste->statut === 'perdue') {
            return ['statut_perdue', null, false, false, null];
        }

        if ($piste->statut === 'abandonnee') {
            return ['statut_abandonnee', null, false, false, null];
        }

        if ($entree === null) {
            return ['hors_pipeline', null, false, false, null];
        }

        if ($derniereEvaluation === null) {
            return ['base_sans_evaluation', null, false, false, null];
        }

        $scoreMin = $derniereEvaluation->grille->score_min;
        $score = $derniereEvaluation->score;
        $d = 100 - $scoreMin;

        if ($d <= 0) {
            return ['progression', null, false, true, $scoreMin];
        }

        if ($score <= $scoreMin) {
            return ['progression', '0.0000', true, false, $scoreMin];
        }

        $progressionE4 = (int) min(10000, max(0, intdiv(($score - $scoreMin) * 10000, $d)));

        return ['progression', CalculProbabilite::enDecimal($progressionE4), false, false, $scoreMin];
    }
}
