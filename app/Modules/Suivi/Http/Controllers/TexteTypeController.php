<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Suivi\Http\Requests\EcritureTexteTypePartielleRequest;
use Modules\Suivi\Http\Requests\EcritureTexteTypeRequest;
use Modules\Suivi\Http\Resources\TexteTypeResource;
use Modules\Suivi\Models\TexteType;

/**
 * Mission dev-backend (ecran 96 « Textes types ») — CRUD complet de
 * suivi_texte_type : GET/POST /referentiels/textes-types, PATCH et DELETE
 * /referentiels/textes-types/{id}.
 *
 * PAS UN REFERENTIEL STANDARD : suivi_texte_type ne porte ni 'actif' ni
 * 'ordre' (contrairement aux cinq referentiels de core servis par
 * Modules\Core\Http\Controllers\ReferentielControllerAbstrait) — ce
 * controleur est DEDIE, il n'en herite pas.
 *
 * FILTRAGE PAR FILIALE : AUCUN appel explicite a filialeDuContexte() ici,
 * meme convention que Modules\Suivi\Http\Controllers\ArticleController —
 * le Global Scope (TexteType::natureCloisonnement() = Structure,
 * filialesAutorisees()) fait deja tout le travail, y compris le
 * retrecissement a UNE SEULE filiale pose par le middleware
 * 'contexte.filiale' pour un role multi-filiale qui fournit X-Filiale-Id
 * (Modules\Core\Http\Middleware\ContexteFiliale::restreindreFilialesAutoriseesA()).
 *
 * SUPPRESSION PHYSIQUE AUTORISEE ICI (destroy()) : suivi_texte_type n'est
 * ni une piste, ni une activite, ni un devis, ni une evaluation — la regle
 * de non-suppression de CLAUDE.md § 4 (RG-22/RG-P20) ne le vise pas, ce
 * sont des textes d'edition reutilisables.
 */
class TexteTypeController extends ControllerAbstrait
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', TexteType::class);

        $textes = TexteType::query()->orderBy('cle')->get();

        return response()->json([
            'data' => TexteTypeResource::collection($textes),
        ]);
    }

    public function store(EcritureTexteTypeRequest $request): JsonResponse
    {
        $this->authorize('create', TexteType::class);

        $utilisateur = $this->utilisateurCourant($request);
        $donnees = $request->validated();

        $texte = $this->traduireConflitUnicite(
            fn () => TexteType::query()->create([
                'cle' => $donnees['cle'],
                'contenu' => $donnees['contenu'],
                'created_by' => $utilisateur->getKey(),
                'updated_by' => $utilisateur->getKey(),
            ]),
            'texte_type_cle_existante',
            'Cette cle est deja utilisee dans cette filiale.',
        );

        return (new TexteTypeResource($texte))->response()->setStatusCode(201);
    }

    public function update(EcritureTexteTypePartielleRequest $request, int $id): JsonResponse
    {
        $texte = TexteType::query()->findOrFail($id);

        $this->authorize('update', $texte);

        $utilisateur = $this->utilisateurCourant($request);
        $donnees = $request->validated();

        $texte = $this->traduireConflitUnicite(
            function () use ($texte, $donnees, $utilisateur): TexteType {
                $texte->fill($donnees);
                $texte->updated_by = $utilisateur->getKey();
                $texte->save();

                return $texte;
            },
            'texte_type_cle_existante',
            'Cette cle est deja utilisee dans cette filiale.',
        );

        return (new TexteTypeResource($texte))->response();
    }

    public function destroy(int $id): Response
    {
        $texte = TexteType::query()->findOrFail($id);

        $this->authorize('delete', $texte);

        $texte->delete();

        return response()->noContent();
    }
}
