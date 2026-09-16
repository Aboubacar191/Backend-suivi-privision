<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Requests\EcritureFilialePartielleRequest;
use Modules\Core\Http\Requests\EcritureFilialeRequest;
use Modules\Core\Http\Resources\FilialeResource;
use Modules\Core\Models\Filiale;
use Modules\Core\Services\ServiceFiliale;

/**
 * API-L1 tag Organisation — GET/POST /filiales, PATCH /filiales/{id}.
 * EF-1.1, US-12.
 */
class FilialeController extends ControllerAbstrait
{
    public function __construct(private readonly ServiceFiliale $service) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Filiale::class);

        $page = $this->service->liste(
            $this->utilisateurCourant($request),
            $request->query('q'),
            $request->has('actif') ? $request->boolean('actif') : null,
            $this->parPage($request),
        );

        return $this->paginee($page, FilialeResource::class, $request);
    }

    public function store(EcritureFilialeRequest $request): JsonResponse
    {
        $this->authorize('create', Filiale::class);

        $filiale = $this->service->creer($request->validated(), $this->utilisateurCourant($request));

        return (new FilialeResource($filiale))->response()->setStatusCode(201);
    }

    public function update(EcritureFilialePartielleRequest $request, int $id): JsonResponse
    {
        $filiale = Filiale::query()->findOrFail($id);

        $this->authorize('update', $filiale);

        $filiale = $this->service->modifier($filiale, $request->validated(), $this->utilisateurCourant($request));

        return (new FilialeResource($filiale))->response();
    }
}
