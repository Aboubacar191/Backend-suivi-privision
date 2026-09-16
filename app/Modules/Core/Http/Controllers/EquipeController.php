<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Requests\EcritureEquipePartielleRequest;
use Modules\Core\Http\Requests\EcritureEquipeRequest;
use Modules\Core\Http\Resources\EquipeResource;
use Modules\Core\Models\Equipe;
use Modules\Core\Services\ServiceEquipe;

/**
 * API-L1 tag Organisation — GET/POST /equipes, PATCH /equipes/{id}.
 * EF-1.2, US-12.
 */
class EquipeController extends ControllerAbstrait
{
    public function __construct(private readonly ServiceEquipe $service) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Equipe::class);

        $page = $this->service->liste(
            $request->query('q'),
            $request->has('actif') ? $request->boolean('actif') : null,
            $this->parPage($request),
        );

        $page->getCollection()->loadMissing('responsable');

        return $this->paginee($page, EquipeResource::class, $request);
    }

    public function store(EcritureEquipeRequest $request): JsonResponse
    {
        $this->authorize('create', Equipe::class);

        $equipe = $this->service->creer($request->validated(), $this->utilisateurCourant($request));
        $equipe->loadMissing('responsable');

        return (new EquipeResource($equipe))->response()->setStatusCode(201);
    }

    public function update(EcritureEquipePartielleRequest $request, int $id): JsonResponse
    {
        $equipe = Equipe::query()->findOrFail($id);

        $this->authorize('update', $equipe);

        $equipe = $this->service->modifier($equipe, $request->validated(), $this->utilisateurCourant($request));
        $equipe->loadMissing('responsable');

        return (new EquipeResource($equipe))->response();
    }
}
