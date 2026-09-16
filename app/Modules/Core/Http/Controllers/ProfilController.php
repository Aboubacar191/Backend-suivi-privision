<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Resources\ProfilUtilisateurResource;
use Modules\Core\Services\ServiceProfil;

/**
 * API-L1 tag Profil — US-15, CA-13. GET /moi.
 */
class ProfilController extends ControllerAbstrait
{
    public function __construct(private readonly ServiceProfil $profil) {}

    public function moi(Request $request): JsonResponse
    {
        return (new ProfilUtilisateurResource(
            $this->profil->pour($this->utilisateurCourant($request))
        ))->response();
    }
}
