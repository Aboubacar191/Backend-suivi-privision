<?php

namespace Modules\Pilotage\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Pilotage\Http\Requests\EcritureBaremeEntreeRequest;
use Modules\Pilotage\Http\Resources\BaremeResource;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Services\VersionBareme;

/**
 * API-L5 tag « Baremes » — POST /pilotage/baremes/entree (EF-P3.1, EF-P3.2,
 * EF-P3.3). Controleur MINCE : delegue integralement a
 * Pilotage\Services\VersionBareme::creerBrouillon (deja livre, jamais
 * reecrit) et a BaremeEntreePolicy (deja livree).
 */
class BaremeEntreeController extends ControllerAbstrait
{
    public function __construct(private readonly VersionBareme $service) {}

    public function store(EcritureBaremeEntreeRequest $request): JsonResponse
    {
        $this->authorize('create', BaremeEntree::class);

        $auteur = $this->utilisateurCourant($request);

        $bareme = $this->service->creerBrouillon(
            (int) $auteur->filiale_id,
            $auteur,
            $request->validated('etapes'),
        );

        $bareme->load(['etapes', 'auteur']);

        return (new BaremeResource($bareme))->response()->setStatusCode(201);
    }
}
