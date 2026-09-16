<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Requests\DefinirPerimetreRequest;
use Modules\Core\Http\Resources\PerimetreResource;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\GestionPerimetre;

/**
 * API-L1 tag Utilisateurs — GET/PUT /utilisateurs/{id}/perimetre. EF-1.4,
 * RG-06, US-13, CA-14, CA-15.
 */
class PerimetreController extends ControllerAbstrait
{
    public function __construct(private readonly GestionPerimetre $service) {}

    public function show(Request $request, int $id): JsonResponse
    {
        // Recherche PAR CLE, hors visiblesPar() : dirigeant_groupe ne
        // figure jamais dans visiblesPar() (ADR-L1-04, roles sans acces a
        // la liste des utilisateurs), pourtant UtilisateurPolicy::voirPerimetre
        // doit pouvoir l'autoriser a consulter SON PROPRE perimetre.
        // L'autorisation reste entierement portee par la Policy ci-dessous.
        $cible = Utilisateur::query()->findOrFail($id);

        $this->authorize('voirPerimetre', $cible);

        $lignes = $this->service->lister($cible)->load(['filiale', 'attribuePar']);

        return (new PerimetreResource(['utilisateur_id' => $cible->getKey(), 'lignes' => $lignes]))->response();
    }

    public function update(DefinirPerimetreRequest $request, int $id): JsonResponse
    {
        $cible = Utilisateur::query()->findOrFail($id);

        $this->authorize('gererPerimetre', Utilisateur::class);

        $this->service->remplacer(
            $cible,
            $request->validated('filiales'),
            $this->utilisateurCourant($request),
            $request->ip(),
        );

        $lignes = $this->service->lister($cible)->load(['filiale', 'attribuePar']);

        return (new PerimetreResource(['utilisateur_id' => $cible->getKey(), 'lignes' => $lignes]))->response();
    }
}
