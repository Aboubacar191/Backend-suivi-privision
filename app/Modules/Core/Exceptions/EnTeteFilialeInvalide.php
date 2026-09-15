<?php

namespace Modules\Core\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * ARCHI-L1 § filtres_cumules.filtre_2_perimetre, resolution 3 — X-Filiale-Id
 * present pour un role multi-filiale mais non entier : 422,
 * errors.X-Filiale-Id.
 */
class EnTeteFilialeInvalide extends RuntimeException
{
    public function __construct()
    {
        parent::__construct("L'en-tete X-Filiale-Id doit etre un entier.");
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'errors' => ['X-Filiale-Id' => [$this->getMessage()]],
        ], 422);
    }
}
