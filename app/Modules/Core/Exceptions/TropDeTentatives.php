<?php

namespace Modules\Core\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * RGL1-04, CA-11 — verrouillage 15 minutes apres 5 echecs de connexion.
 * standards._ajout_du_429 : etat distinct de l'echec d'identification (429,
 * pas 401), avec Retry-After.
 */
class TropDeTentatives extends RuntimeException
{
    public function __construct(public readonly int $secondesAvantNouvelleTentative)
    {
        parent::__construct('Trop de tentatives. Reessayez dans 15 minutes.');
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => 'RGL1-04',
        ], 429)->header('Retry-After', (string) $this->secondesAvantNouvelleTentative);
    }
}
