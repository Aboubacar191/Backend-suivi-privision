<?php

namespace Modules\Pilotage\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Pilotage\Http\Resources\BaremeResource;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\GrilleScoring;
use Modules\Pilotage\Services\ActivationBareme;
use Modules\Pilotage\Services\ActivationGrille;

/**
 * API-L5 tag « Baremes » — GET /pilotage/baremes, POST
 * /pilotage/baremes/{id}/activer (EF-P3.1, EF-P3.3, EF-P4.1, EF-P4.3,
 * RG-P06, ADR-L5-03). Controleur MINCE : delegue l'activation a
 * Pilotage\Services\ActivationBareme ou ActivationGrille (deja livres,
 * jamais reecrits) et l'autorisation a BaremeEntreePolicy/GrilleScoringPolicy
 * (deja livrees).
 *
 * PIEGE DE ROUTAGE (API-L5, x-arbitrages ARB-L5-03) : le parametre 'type'
 * est OBLIGATOIRE sur activer() — les deux familles partagent le meme
 * espace de bigserial.
 */
class BaremeController extends ControllerAbstrait
{
    public function __construct(
        private readonly ActivationBareme $activationBareme,
        private readonly ActivationGrille $activationGrille,
    ) {}

    /**
     * GET /pilotage/baremes — PAGINEE (a la difference des lignes d'offre,
     * ARB-L5-02) : une version est creee a chaque revision, l'ensemble croit
     * sans borne connue. Les deux familles sont MELANGEES dans 'data' sans
     * filtre 'type' (voulu, ARB-L5-03) : le champ 'type' du DTO Bareme leve
     * l'ambiguite pour le client.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', BaremeEntree::class);
        $this->authorize('viewAny', GrilleScoring::class);

        $donnees = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'par_page' => ['sometimes', 'integer', 'min:1'],
            'type' => ['sometimes', 'string', 'in:entree,scoring'],
            'version' => ['sometimes', 'integer', 'min:1'],
            'statut' => ['sometimes', 'string', 'in:brouillon,actif,archive'],
        ]);

        $type = $donnees['type'] ?? null;
        $version = $donnees['version'] ?? null;
        $statut = $donnees['statut'] ?? null;

        $elements = [];

        if ($type === null || $type === 'entree') {
            $requeteBareme = BaremeEntree::query()->with(['etapes', 'auteur']);
            $this->appliquerFiltres($requeteBareme, $version, $statut);
            $elements = array_merge($elements, $requeteBareme->get()->all());
        }

        if ($type === null || $type === 'scoring') {
            $requeteGrille = GrilleScoring::query()->with(['criteres.options', 'auteur']);
            $this->appliquerFiltres($requeteGrille, $version, $statut);
            $elements = array_merge($elements, $requeteGrille->get()->all());
        }

        usort($elements, static function (BaremeEntree|GrilleScoring $a, BaremeEntree|GrilleScoring $b): int {
            $typeA = $a instanceof GrilleScoring ? 'scoring' : 'entree';
            $typeB = $b instanceof GrilleScoring ? 'scoring' : 'entree';

            return $typeA <=> $typeB ?: $b->version <=> $a->version;
        });

        $parPage = $this->parPage($request);
        $page = max(1, (int) $request->query('page', 1));
        $total = count($elements);
        $pageElements = array_slice($elements, ($page - 1) * $parPage, $parPage);

        $paginateur = new LengthAwarePaginator($pageElements, $total, $parPage, $page);

        return $this->paginee($paginateur, BaremeResource::class, $request);
    }

    /**
     * POST /pilotage/baremes/{id}/activer?type=entree|scoring — ARB-L5-03.
     * 'type' absent ou hors enum : 422 DE FORME. {id} existant dans l'AUTRE
     * famille : 404 (il ne designe pas une ressource de l'appelant dans cet
     * espace de nommage), jamais un 409.
     */
    public function activer(Request $request, int $id): JsonResponse
    {
        $donnees = $request->validate([
            'type' => ['required', 'string', 'in:entree,scoring'],
        ]);

        if ($donnees['type'] === 'entree') {
            $bareme = BaremeEntree::query()->with(['etapes', 'auteur'])->findOrFail($id);
            $this->authorize('activer', $bareme);

            $bareme = $this->activationBareme->activer($bareme, $this->utilisateurCourant($request));
            $bareme->load(['etapes', 'auteur']);

            return (new BaremeResource($bareme))->response();
        }

        $grille = GrilleScoring::query()->with(['criteres.options', 'auteur'])->findOrFail($id);
        $this->authorize('activer', $grille);

        $grille = $this->activationGrille->activer($grille, $this->utilisateurCourant($request));
        $grille->load(['criteres.options', 'auteur']);

        return (new BaremeResource($grille))->response();
    }

    /**
     * @param  Builder<BaremeEntree>|Builder<GrilleScoring>  $requete
     */
    private function appliquerFiltres(Builder $requete, ?int $version, ?string $statut): void
    {
        if ($version !== null) {
            $requete->where('version', $version);
        }

        if ($statut !== null) {
            $requete->where('statut', $statut);
        }
    }
}
