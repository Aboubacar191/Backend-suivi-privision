<?php

namespace Modules\Pilotage\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Rules\BooleenRequete;
use Modules\Pilotage\Http\Controllers\Concerns\DetermineScorePerime;
use Modules\Pilotage\Http\Resources\LignePipelineResource;
use Modules\Pilotage\Http\Resources\TotauxPipelineResource;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\Evaluation;
use Modules\Pilotage\Services\VuePipeline;

/**
 * API-L5 tag « Pipeline » — GET /pilotage/pipeline (EF-P5.4, EF-P5.5,
 * EF-P5.8, RG-P08, RG-P09, RG-P11, RG-P13, ADR-L5-08). Controleur MINCE :
 * probabilite/valeur/ca_pondere sont calcules par Pilotage\Services\
 * VuePipeline::composer() EN FORME GROUPEE (deja livre, jamais reecrit) —
 * AUCUNE boucle n'appelle CalculProbabilite ou ValeurPiste piste par piste.
 *
 * TRI ET FILTRE SUR probabilite/ca_pondere NON SUPPORTES EN L5 (ADR-L5-08,
 * AMB-L5-09) : l'enumeration 'tri' du contrat ne porte QUE des colonnes
 * reelles, refusant les deux explicitement en 422 DE FORME (regle 'in').
 */
class PipelineController extends ControllerAbstrait
{
    use DetermineScorePerime;

    /** @var list<string> */
    private const TRIS_VALIDES = ['date_entree', 'valeur_piste', 'score', 'ligne_offre', 'etape', 'concurrence'];

    public function __construct(
        private readonly VuePipeline $vuePipeline,
        private readonly ResolveurParametreFiliale $parametres,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', EntreePipeline::class);

        $utilisateur = $this->utilisateurCourant($request);
        $donnees = $this->validerFiltres($request);
        $pistes = $this->pistesFiltrees($utilisateur, $donnees);

        $lignes = $this->composerLignes($pistes, $donnees);

        $this->trier($lignes, $donnees['tri'] ?? 'date_entree', $donnees['sens'] ?? 'desc');

        $filialeId = $this->filialeDuContexte($request, $utilisateur);

        return $this->reponse($request, $lignes, $filialeId);
    }

    /**
     * @return array<string, mixed>
     */
    private function validerFiltres(Request $request): array
    {
        $donnees = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'par_page' => ['sometimes', 'integer', 'min:1'],
            'ligne_offre_id' => ['sometimes', 'integer', 'min:1'],
            'commercial_id' => ['sometimes', 'integer', 'min:1'],
            'score_perime' => ['sometimes', new BooleenRequete],
            'statut' => ['sometimes', 'string', 'in:en_cours,offre_emise,negociation,gagnee,perdue,abandonnee,veille'],
            'tri' => ['sometimes', 'string', 'in:'.implode(',', self::TRIS_VALIDES)],
            'sens' => ['sometimes', 'string', 'in:asc,desc'],
        ]);

        // BooleenRequete valide la CHAINE de requete ('true'/'1'/...) mais ne
        // la CONVERTIT pas : $request->validate() rend la valeur BRUTE. Sans
        // ce cast, 'score_perime' !== $scorePerime (bool reel, ci-dessous)
        // compare toujours une string a un bool -> toujours inegal -> TOUT
        // est filtre, silencieusement (aucune erreur, juste 0 resultat).
        // BUG REEL trouve le 2026-09-30 : "a faire" vide sur Mon pilotage.
        if (array_key_exists('score_perime', $donnees)) {
            $donnees['score_perime'] = $request->boolean('score_perime');
        }

        return $donnees;
    }

    /**
     * @param  array<string, mixed>  $donnees
     * @return EloquentCollection<int, Piste>
     */
    private function pistesFiltrees(Utilisateur $utilisateur, array $donnees): EloquentCollection
    {
        $requete = Piste::visiblesPar($utilisateur)
            ->whereExists(function ($sous): void {
                $sous->selectRaw('1')
                    ->from('pilotage_entree_pipeline')
                    ->whereColumn('pilotage_entree_pipeline.piste_id', 'core_piste.id');
            })
            ->with(['tiers', 'porteur']);

        if (isset($donnees['statut'])) {
            $requete->where('statut', $donnees['statut']);
        }

        if (isset($donnees['commercial_id'])) {
            $requete->where('porteur_id', $donnees['commercial_id']);
        }

        if (isset($donnees['ligne_offre_id'])) {
            $this->restreindreParLigneOffre($requete, (int) $donnees['ligne_offre_id']);
        }

        return $requete->get();
    }

    /**
     * @param  Builder<Piste>  $requete
     */
    private function restreindreParLigneOffre(Builder $requete, int $ligneOffreId): void
    {
        $requete->whereExists(function ($sous) use ($ligneOffreId): void {
            $sous->selectRaw('1')
                ->from('pilotage_entree_pipeline')
                ->whereColumn('pilotage_entree_pipeline.piste_id', 'core_piste.id')
                ->where('pilotage_entree_pipeline.ligne_offre_id', $ligneOffreId);
        });
    }

    /**
     * @param  EloquentCollection<int, Piste>  $pistes
     * @param  array<string, mixed>  $donnees
     * @return list<array<string, mixed>>
     */
    private function composerLignes(EloquentCollection $pistes, array $donnees): array
    {
        $pisteIds = $pistes->pluck('id')->all();

        $entrees = EntreePipeline::query()->whereIn('piste_id', $pisteIds)->with(['ligneOffre', 'etapeBareme'])->get()->keyBy('piste_id');

        $dernieresEvaluations = Evaluation::query()
            ->whereIn('piste_id', $pisteIds)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get()
            ->groupBy('piste_id')
            ->map(fn ($evaluations) => $evaluations->first());

        $devisActifs = Devis::query()
            ->whereIn('piste_id', $pisteIds)
            ->whereIn('statut', ['emis', 'accepte'])
            ->pluck('piste_id')
            ->unique()
            ->flip();

        // Pilotage\Services\VuePipeline::composer() — forme GROUPEE, anti
        // N+1 : probabilite/valeur_piste/ca_pondere de TOUTES les pistes en
        // un nombre constant de requetes, quel que soit N (ADR-L5-08).
        $vueParPiste = collect($this->vuePipeline->composer($pistes)['lignes'])->keyBy('piste_id');

        $lignes = [];

        foreach ($pistes as $piste) {
            $ligne = $this->composerLigne($piste, $entrees, $dernieresEvaluations, $devisActifs, $vueParPiste, $donnees);

            if ($ligne !== null) {
                $lignes[] = $ligne;
            }
        }

        return $lignes;
    }

    /**
     * @param  Collection<int, EntreePipeline>  $entrees
     * @param  Collection<int, Evaluation>  $dernieresEvaluations
     * @param  Collection<int, int>  $devisActifs
     * @param  Collection<int, array{piste_id: int, probabilite: ?string, valeur_piste: int, ca_pondere: int}>  $vueParPiste
     * @param  array<string, mixed>  $donnees
     * @return array<string, mixed>|null
     */
    private function composerLigne(Piste $piste, Collection $entrees, Collection $dernieresEvaluations, Collection $devisActifs, Collection $vueParPiste, array $donnees): ?array
    {
        $entree = $entrees->get($piste->getKey());

        if ($entree === null) {
            return null;
        }

        $evaluation = $dernieresEvaluations->get($piste->getKey());
        $scorePerime = $this->scoreEstPerime($this->parametres, $piste->filiale_id, $evaluation?->date);

        if (isset($donnees['score_perime']) && $donnees['score_perime'] !== $scorePerime) {
            return null;
        }

        $vueLigne = $vueParPiste->get($piste->getKey());

        return [
            'piste' => $piste,
            'ligne_offre' => $entree->ligneOffre,
            'commercial' => $piste->porteur,
            'date_entree' => $entree->date_entree->toDateString(),
            'etape' => $entree->etapeBareme,
            'concurrence_a_entree' => $entree->concurrence_a_entree,
            'probabilite_base' => $entree->probabilite_base,
            'plafond' => $entree->plafond,
            'probabilite' => $vueLigne['probabilite'] ?? null,
            'score' => $evaluation?->score,
            'date_dernier_score' => $evaluation?->date?->toJSON(),
            'score_perime' => $scorePerime,
            'valeur_piste' => $vueLigne['valeur_piste'] ?? 0,
            'source_valeur' => $devisActifs->has($piste->getKey()) ? 'devis' : 'montant_estime',
            'ca_pondere' => $vueLigne['ca_pondere'] ?? 0,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lignes
     */
    private function reponse(Request $request, array $lignes, int $filialeId): JsonResponse
    {
        $pipelineBrut = array_sum(array_column($lignes, 'valeur_piste'));
        $pipelinePondere = array_sum(array_column($lignes, 'ca_pondere'));
        $total = count($lignes);

        $parPage = $this->parPage($request);
        $page = max(1, (int) $request->query('page', 1));
        $pageLignes = array_slice($lignes, ($page - 1) * $parPage, $parPage);

        return response()->json([
            'data' => LignePipelineResource::collection($pageLignes),
            'meta' => [
                'page' => $page,
                'par_page' => $parPage,
                'total' => $total,
                'total_pages' => $parPage > 0 ? (int) ceil($total / $parPage) : 0,
            ],
            'totaux' => (new TotauxPipelineResource([
                'pipeline_brut' => $pipelineBrut,
                'pipeline_pondere' => $pipelinePondere,
                'nb_pistes' => $total,
                // Ecran s26 « Revue de pipeline » — parametre de la VUE, pas
                // d'une ligne : un seul appel, jamais un par piste (meme
                // discipline ADR-L5-08 que probabilite/ca_pondere).
                'delai_score_perime_jours' => $this->delaiScorePerimeJours($this->parametres, $filialeId),
            ]))->toArray($request),
        ]);
    }

    /**
     * ENUMERATION FERMEE DE COLONNES REELLES (ADR-L5-08) : 'probabilite' et
     * 'ca_pondere' sont deja refuses en amont par la regle 'in' de
     * validation, cette methode ne les voit jamais.
     *
     * @param  list<array<string, mixed>>  $lignes
     */
    private function trier(array &$lignes, string $tri, string $sens): void
    {
        $extracteur = match ($tri) {
            'valeur_piste' => static fn (array $ligne): mixed => $ligne['valeur_piste'],
            'score' => static fn (array $ligne): mixed => $ligne['score'],
            'ligne_offre' => static fn (array $ligne): mixed => $ligne['ligne_offre']->libelle,
            'etape' => static fn (array $ligne): mixed => $ligne['etape']?->rang,
            'concurrence' => static fn (array $ligne): mixed => $ligne['concurrence_a_entree'],
            default => static fn (array $ligne): mixed => $ligne['date_entree'],
        };

        usort($lignes, static function (array $a, array $b) use ($extracteur, $sens): int {
            $va = $extracteur($a);
            $vb = $extracteur($b);

            if ($va === null && $vb === null) {
                return 0;
            }

            if ($va === null) {
                return 1;
            }

            if ($vb === null) {
                return -1;
            }

            $comparaison = $va <=> $vb;

            return $sens === 'asc' ? $comparaison : -$comparaison;
        });
    }
}
