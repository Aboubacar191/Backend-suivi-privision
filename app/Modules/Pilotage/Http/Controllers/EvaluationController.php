<?php

namespace Modules\Pilotage\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Piste;
use Modules\Pilotage\Http\Controllers\Concerns\DeriveValeurPisteEtSource;
use Modules\Pilotage\Http\Controllers\Concerns\DetermineScorePerime;
use Modules\Pilotage\Http\Requests\EcritureEvaluationRequest;
use Modules\Pilotage\Http\Resources\EvaluationResource;
use Modules\Pilotage\Http\Resources\GrilleActivePourSaisieResource;
use Modules\Pilotage\Http\Resources\ResultatEvaluationResource;
use Modules\Pilotage\Models\CritereScoring;
use Modules\Pilotage\Models\Evaluation as EvaluationModele;
use Modules\Pilotage\Models\GrilleScoring;
use Modules\Pilotage\Services\CalculProbabilite;
use Modules\Pilotage\Services\Evaluation as EvaluationService;
use Modules\Pilotage\Services\HistoriqueProbabilite;
use Modules\Pilotage\Services\PreremplissageCritere;
use Modules\Pilotage\Services\ValeurPiste;

/**
 * API-L5 tag « Evaluations » — GET/POST /pilotage/pistes/{id}/evaluations
 * (EF-P4.3 a EF-P4.9, RG-P06 a RG-P08, RG-P20). Controleur MINCE : delegue
 * l'enregistrement a Pilotage\Services\Evaluation (deja livre, jamais
 * reecrit), le preremplissage a Pilotage\Services\PreremplissageCritere, et
 * les probabilites/valeurs a CalculProbabilite/ValeurPiste — tous deja
 * livres. AUCUNE route PATCH ni DELETE (RG-P20).
 */
class EvaluationController extends ControllerAbstrait
{
    use DeriveValeurPisteEtSource;
    use DetermineScorePerime;

    /** @var list<string> */
    private const RELATIONS = ['grille', 'auteur', 'activiteDeclenchante', 'details.critere', 'details.option'];

    public function __construct(
        private readonly EvaluationService $service,
        private readonly PreremplissageCritere $preremplissage,
        private readonly CalculProbabilite $calculProbabilite,
        private readonly ValeurPiste $valeurPiste,
        private readonly ResolveurParametreFiliale $parametres,
    ) {}

    public function index(Request $request, int $id): JsonResponse
    {
        $piste = Piste::query()->findOrFail($id);

        $this->authorize('view', $this->evaluationAccessible($piste));

        $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'par_page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $page = EvaluationModele::query()
            ->where('piste_id', $piste->getKey())
            ->with(self::RELATIONS)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate($this->parPage($request));

        $derniereDate = EvaluationModele::query()->where('piste_id', $piste->getKey())->max('date');

        return response()->json([
            'data' => collect($page->items())->map(fn (EvaluationModele $e) => (new EvaluationResource($e))->toArray($request))->values()->all(),
            'meta' => [
                'page' => $page->currentPage(),
                'par_page' => $page->perPage(),
                'total' => $page->total(),
                'total_pages' => $page->lastPage(),
            ],
            'grille_active' => $this->grilleActive($piste),
            'score_perime' => $this->scoreEstPerime($this->parametres, $piste->filiale_id, $derniereDate),
        ]);
    }

    public function store(EcritureEvaluationRequest $request, int $id): JsonResponse
    {
        $piste = Piste::query()->findOrFail($id);

        $this->authorize('create', [EvaluationModele::class, $piste]);

        $probabiliteAvant = $this->calculProbabilite->pourPiste($piste->getKey());

        $evaluation = $this->service->enregistrer(
            $piste,
            $this->utilisateurCourant($request),
            $request->validated('options'),
            $request->validated('commentaire'),
            $request->validated('activite_declenchante_id'),
        );

        $evaluation->load(self::RELATIONS);

        $probabiliteApres = $this->calculProbabilite->pourPiste($piste->getKey());
        [$valeurPiste, $sourceValeur] = $this->valeurEtSourcePourPiste($this->valeurPiste, $piste->getKey());

        $caPondere = ($probabiliteApres === null || $valeurPiste === null)
            ? null
            : HistoriqueProbabilite::caPondere($valeurPiste, $probabiliteApres);

        $resultat = [
            'evaluation' => $evaluation,
            'score' => $evaluation->score,
            'probabilite_avant' => $probabiliteAvant,
            'probabilite_apres' => $probabiliteApres,
            'ca_pondere' => $caPondere,
            'valeur_piste' => $valeurPiste,
            'source_valeur' => $sourceValeur,
            'diagnostic' => $this->diagnostic($evaluation),
        ];

        return (new ResultatEvaluationResource($resultat))->response()->setStatusCode(201);
    }

    /**
     * EvaluationPolicy::view — instance NON PERSISTEE, meme patron que
     * Suivi\Http\Controllers\CouvertureController : le droit derive de la
     * piste, la Policy n'a pas besoin d'une ligne pilotage.evaluation reelle.
     */
    private function evaluationAccessible(Piste $piste): EvaluationModele
    {
        $evaluation = new EvaluationModele(['piste_id' => $piste->getKey(), 'filiale_id' => $piste->filiale_id]);
        $evaluation->setRelation('piste', $piste);

        return $evaluation;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function grilleActive(Piste $piste): ?array
    {
        $grille = GrilleScoring::query()
            ->where('filiale_id', $piste->filiale_id)
            ->where('statut', 'actif')
            ->with('criteres.options')
            ->first();

        if ($grille === null) {
            return null;
        }

        $criteres = $grille->criteres->sortBy('ordre')->values()->map(function (CritereScoring $critere) use ($piste): array {
            // ADR-L5-06, strategie PULL — calcule A LA DEMANDE, ECRIT NULLE
            // PART. null uniquement quand AUCUNE source n'est declaree, ou
            // 'porteur_interne' (EF-P4.8, non implemente en L5) : a ne pas
            // confondre avec source = 'indisponible', rendue PAR LE SERVICE
            // quand une proposition etait attendue et n'a pas pu etre faite.
            $preremplissage = ($critere->source_preremplissage === null || $critere->source_preremplissage === 'porteur_interne')
                ? null
                : $this->preremplissage->pourCritere($critere, $piste->getKey());

            return ['critere' => $critere, 'preremplissage' => $preremplissage];
        })->all();

        return (new GrilleActivePourSaisieResource(['grille' => $grille, 'criteres' => $criteres]))->toArray(request());
    }

    /**
     * AMB-L5-04 — forme DERIVEE des donnees deja enregistrees (detail de
     * l'evaluation, maximum de chaque critere DANS LA VERSION DE GRILLE
     * UTILISEE) : aucune regle de gestion inventee. Lignes triees par
     * ecart DECROISSANT.
     *
     * @return list<array{critere_id: int, critere_libelle: string, option_libelle: ?string, points: int, points_max: int, ecart: int}>
     */
    private function diagnostic(EvaluationModele $evaluation): array
    {
        $lignes = [];

        foreach ($evaluation->details as $detail) {
            $pointsMax = (int) $detail->critere->options()->max('points');

            $lignes[] = [
                'critere_id' => $detail->critere_id,
                'critere_libelle' => $detail->critere->libelle,
                'option_libelle' => $detail->option->libelle,
                'points' => $detail->points,
                'points_max' => $pointsMax,
                'ecart' => $pointsMax - $detail->points,
            ];
        }

        usort($lignes, static fn (array $a, array $b): int => $b['ecart'] <=> $a['ecart']);

        return $lignes;
    }
}
