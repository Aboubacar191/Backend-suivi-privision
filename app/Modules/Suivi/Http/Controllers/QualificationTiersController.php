<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Tiers;
use Modules\Suivi\Http\Requests\EcritureQualificationTiersRequest;
use Modules\Suivi\Http\Resources\QualificationTiersResource;
use Modules\Suivi\Models\QualificationTiers as ModeleQualificationTiers;
use Modules\Suivi\Services\QualificationTiers as ServiceQualificationTiers;

/**
 * Decision LLM Council D3 (16/11/2026) — GET/PUT /suivi/tiers/{id}/qualification.
 *
 * Controleur mince (CLAUDE.md § 2) : delegue a
 * Modules\Suivi\Services\QualificationTiers.
 */
class QualificationTiersController extends ControllerAbstrait
{
    public function __construct(private readonly ServiceQualificationTiers $service) {}

    public function show(int $tiersId): JsonResponse
    {
        $tiers = Tiers::query()->findOrFail($tiersId);

        $this->authorize('view', new ModeleQualificationTiers([
            'tiers_id' => $tiers->getKey(),
            'filiale_id' => $tiers->filiale_id,
        ]));

        $qualification = $this->service->consulter($tiers);

        return (new QualificationTiersResource($qualification))->response();
    }

    public function update(EcritureQualificationTiersRequest $request, int $tiersId): JsonResponse
    {
        $tiers = Tiers::query()->findOrFail($tiersId);

        $this->authorize('update', new ModeleQualificationTiers([
            'tiers_id' => $tiers->getKey(),
            'filiale_id' => $tiers->filiale_id,
        ]));

        $qualification = $this->service->enregistrer(
            $tiers,
            $request->validated(),
            $this->utilisateurCourant($request),
        );

        return (new QualificationTiersResource($qualification))->response()->setStatusCode(200);
    }
}
