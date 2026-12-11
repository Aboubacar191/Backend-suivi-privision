<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Rules\BooleenRequete;
use Modules\Suivi\Http\Requests\EcritureArticlePartielleRequest;
use Modules\Suivi\Http\Requests\EcritureArticleRequest;
use Modules\Suivi\Http\Requests\EcritureImportArticlesRequest;
use Modules\Suivi\Http\Resources\ArticleDetailResource;
use Modules\Suivi\Http\Resources\ArticleResource;
use Modules\Suivi\Models\Article;
use Modules\Suivi\Services\CatalogueArticle;

/**
 * API-L4 tag Catalogue — GET/POST /suivi/articles, PATCH
 * /suivi/articles/{id}, POST /suivi/articles/import. EF-11.x, RG-30
 * (gel du catalogue, hors perimetre de ce controleur), RG-22 (AUCUNE route
 * DELETE : le retrait est { actif: false } via PATCH).
 *
 * Controleur MINCE : delegue integralement a
 * Modules\Suivi\Services\CatalogueArticle et a ArticlePolicy (deja livree,
 * non modifiee). Aucune requete d'ecriture ici, aucun calcul metier
 * (CLAUDE.md § 2). Le filtrage de LISTE reste dans le controleur, meme
 * convention que Modules\Suivi\Http\Controllers\ActionSuiviController.
 *
 * CONFIDENTIALITE DU PRIX DE REVIENT (ARCHI-L4 conventions.
 * confidentialite_du_prix_de_revient) — DECISION PRISE ICI, PAR LE SERVEUR,
 * JAMAIS PAR LE CLIENT : GET rend ArticleDetailResource (prix_revient
 * inclus) aux seuls roles responsable_commercial/dg_filiale,
 * ArticleResource (sans prix_revient) a tout autre role autorise par
 * ArticlePolicy::viewAny — y compris admin_groupe, qui de toute facon
 * n'obtient qu'un ensemble vide via le Global Scope (nature Commerciale).
 * POST/PATCH/import sont RESERVES a responsable_commercial et dg_filiale
 * (ArticlePolicy::create/update) : les deux seuls roles autorises a
 * ecrire sont precisement ceux autorises a lire le prix de revient, donc
 * leur reponse est TOUJOURS ArticleDetailResource, sans avoir a la choisir.
 */
class ArticleController extends ControllerAbstrait
{
    /** @var list<string> */
    private const ROLES_DETAIL = ['responsable_commercial', 'dg_filiale'];

    public function __construct(private readonly CatalogueArticle $service) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Article::class);

        $request->validate([
            'actif' => ['sometimes', new BooleenRequete],
            'type' => ['sometimes', 'string', 'in:materiel,licence,service,abonnement'],
            'categorie_solution_id' => ['sometimes', 'integer', 'min:1'],
            'recurrent' => ['sometimes', new BooleenRequete],
            'q' => ['sometimes', 'string', 'max:180'],
        ]);

        $requete = Article::query()->with('categorieSolution');

        $this->appliquerFiltres($requete, $request);

        $page = $requete->orderBy('designation')->paginate($this->parPage($request));

        return $this->paginee($page, $this->classeResourceLecture($request), $request);
    }

    public function store(EcritureArticleRequest $request): JsonResponse
    {
        $this->authorize('create', Article::class);

        $article = $this->service->creer($request->validated(), $this->utilisateurCourant($request));

        $article->loadMissing('categorieSolution');

        return (new ArticleDetailResource($article))->response()->setStatusCode(201);
    }

    public function update(EcritureArticlePartielleRequest $request, int $id): JsonResponse
    {
        $article = Article::query()->findOrFail($id);

        $this->authorize('update', $article);

        $article = $this->service->modifier($article, $request->validated(), $this->utilisateurCourant($request));

        $article->loadMissing('categorieSolution');

        return (new ArticleDetailResource($article))->response();
    }

    public function import(EcritureImportArticlesRequest $request): JsonResponse
    {
        $this->authorize('create', Article::class);

        /** @var list<array<string, mixed>> $articles */
        $articles = $request->validated('articles');
        $mode = (string) $request->validated('mode', 'creation_seule');

        $resultat = $this->service->importer($articles, $mode, $this->utilisateurCourant($request));

        collect($resultat['data'])->each(fn (Article $article) => $article->loadMissing('categorieSolution'));

        return response()->json([
            'crees' => $resultat['crees'],
            'mis_a_jour' => $resultat['mis_a_jour'],
            'total_soumis' => count($articles),
            'data' => ArticleDetailResource::collection($resultat['data']),
        ], 201);
    }

    /**
     * ARCHI-L4 conventions.confidentialite_du_prix_de_revient — la regle
     * vit ICI, dans la couche HTTP, jamais dans le SELECT.
     *
     * @return class-string<ArticleResource>
     */
    private function classeResourceLecture(Request $request): string
    {
        return $this->utilisateurCourant($request)->hasAnyRole(self::ROLES_DETAIL)
            ? ArticleDetailResource::class
            : ArticleResource::class;
    }

    /**
     * @param  Builder<Article>  $requete
     */
    private function appliquerFiltres(Builder $requete, Request $request): void
    {
        if ($request->has('actif')) {
            $requete->where('actif', $request->boolean('actif'));
        }

        if (($type = $request->query('type')) !== null) {
            $requete->where('type', $type);
        }

        if (($categorieSolutionId = $request->integer('categorie_solution_id')) > 0) {
            // Hors perimetre : page VIDE, jamais 403 (API-L4).
            $requete->where('categorie_solution_id', $categorieSolutionId);
        }

        if ($request->has('recurrent')) {
            $requete->where('recurrent', $request->boolean('recurrent'));
        }

        if (($q = $request->query('q')) !== null && $q !== '') {
            // Recherche de PREFIXE (ILIKE 'valeur%'), servie par l'index
            // partiel (filiale_id, designation) WHERE actif — API-L4.
            $requete->where(function (Builder $sous) use ($q): void {
                $sous->where('reference', 'LIKE', $q.'%')
                    ->orWhere('designation', 'LIKE', $q.'%');
            });
        }
    }
}
