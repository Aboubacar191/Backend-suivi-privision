<?php

namespace Modules\Pilotage\Http\Controllers;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Rules\BooleenRequete;
use Modules\Pilotage\Http\Requests\EcritureLigneOffrePartielleRequest;
use Modules\Pilotage\Http\Requests\EcritureLigneOffreRequest;
use Modules\Pilotage\Http\Resources\LigneOffreResource;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Models\LigneOffreCategorie;

/**
 * API-L5 tag « Lignes d'offre » — GET/POST /pilotage/lignes-offre,
 * PATCH /pilotage/lignes-offre/{id} (EF-P2.1, EF-P2.4, RG-P02).
 *
 * AUCUN Service dedie n'a ete livre pour ce referentiel (a la difference des
 * baremes et grilles) : la creation/modification est une ECRITURE SIMPLE —
 * assignation de champs et synchronisation d'une table pivot, aucun calcul,
 * aucune transition d'etat, aucune regle de gestion au sens de CLAUDE.md § 2.
 * Signale au rapport de livraison (le Service generique
 * Modules\Core\Services\ServiceReferentiel ne peut pas etre reutilise :
 * Modules\Pilotage\Models\LigneOffre n'etend pas Modules\Core\Models\
 * Referentiel — ni la table ni les champs ne correspondent, EF-P2.2 ajoute
 * la table pivot categories_solution).
 *
 * PAS DE ROUTE DELETE (EF-P2.4) : la sortie est actif = false, couverte par
 * update().
 */
class LigneOffreController extends ControllerAbstrait
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', LigneOffre::class);

        // ARB-L5-02 : referentiel de parametrage rendu ENTIER, jamais pagine.
        // 'page'/'par_page' sont refuses en 422 DE FORME (regle prohibited),
        // pas silencieusement ignores.
        $request->validate([
            'actif' => ['sometimes', new BooleenRequete],
            'page' => ['prohibited'],
            'par_page' => ['prohibited'],
        ]);

        $requete = LigneOffre::query()->orderBy('ordre')->orderBy('libelle');

        if ($request->has('actif')) {
            $requete->where('actif', $request->boolean('actif'));
        }

        $lignes = $requete->get();

        $this->chargerCategories($lignes);

        return response()->json([
            'data' => LigneOffreResource::collection($lignes),
            'total' => $lignes->count(),
        ]);
    }

    public function store(EcritureLigneOffreRequest $request): JsonResponse
    {
        $this->authorize('create', LigneOffre::class);

        $utilisateur = $this->utilisateurCourant($request);
        $donnees = $request->validated();
        $categories = $donnees['categories_solution_ids'] ?? [];
        unset($donnees['categories_solution_ids']);

        $donnees['filiale_id'] = $utilisateur->filiale_id;
        $donnees['created_by'] = $utilisateur->getKey();
        $donnees['updated_by'] = $utilisateur->getKey();

        $ligne = LigneOffre::query()->create($donnees);

        $this->synchroniserCategories($ligne, $categories, $utilisateur->getKey());
        $ligne->refresh();
        $this->chargerCategories(new Collection([$ligne]));

        return (new LigneOffreResource($ligne))->response()->setStatusCode(201);
    }

    public function update(EcritureLigneOffrePartielleRequest $request, int $id): JsonResponse
    {
        $ligne = LigneOffre::query()->findOrFail($id);

        $this->authorize('update', $ligne);

        $utilisateur = $this->utilisateurCourant($request);
        $donnees = $request->validated();
        $categoriesFournies = array_key_exists('categories_solution_ids', $donnees);
        $categories = $donnees['categories_solution_ids'] ?? [];
        unset($donnees['categories_solution_ids']);

        $donnees['updated_by'] = $utilisateur->getKey();
        $ligne->fill($donnees)->save();

        if ($categoriesFournies) {
            $this->synchroniserCategories($ligne, $categories, $utilisateur->getKey());
        }

        $ligne->refresh();
        $this->chargerCategories(new Collection([$ligne]));

        return (new LigneOffreResource($ligne))->response();
    }

    /**
     * @param  list<int>  $categorieIds
     */
    private function synchroniserCategories(LigneOffre $ligne, array $categorieIds, int $auteurId): void
    {
        LigneOffreCategorie::query()->where('ligne_offre_id', $ligne->getKey())->delete();

        foreach ($categorieIds as $categorieId) {
            LigneOffreCategorie::query()->create([
                'filiale_id' => $ligne->filiale_id,
                'ligne_offre_id' => $ligne->getKey(),
                'categorie_solution_id' => $categorieId,
                'created_by' => $auteurId,
                'updated_by' => $auteurId,
            ]);
        }
    }

    /**
     * Charge les rattachements pivot -> categorie (Modules\Core\Models\
     * CategorieSolution) et les attache SOUS LE NOM 'categoriesSolution' par
     * setRelation() : Modules\Pilotage\Models\LigneOffre (modele deja livre,
     * jamais reecrit) ne declare pas cette relation, mais
     * Illuminate\Database\Eloquent\Model::getAttribute() lit le tableau des
     * relations CHARGEES avant de chercher une methode de relation — aucune
     * requete supplementaire n'est emise par LigneOffreResource.
     *
     * @param  Collection<int, LigneOffre>  $lignes
     */
    private function chargerCategories(Collection $lignes): void
    {
        $ids = $lignes->pluck('id')->all();

        if ($ids === []) {
            return;
        }

        $pivots = LigneOffreCategorie::query()
            ->whereIn('ligne_offre_id', $ids)
            ->with('categorieSolution')
            ->get()
            ->groupBy('ligne_offre_id');

        foreach ($lignes as $ligne) {
            $ligne->setRelation('categoriesSolution', $pivots->get($ligne->getKey(), new Collection));
        }
    }
}
