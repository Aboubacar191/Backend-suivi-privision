<?php

namespace Modules\Core\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * ARCHI-L1 § filtres_cumules.filtre_2_perimetre, resolution 4 — RGL1-03,
 * CA-17 : X-Filiale-Id forge sur une filiale hors perimetre (ou inexistante,
 * a dessein indiscernable — enumeration des filiales du groupe) : 403,
 * { message, code: "RG-06" }. La journalisation est faite par l'appelant
 * (Modules\Core\Http\Middleware\ContexteFiliale) AVANT de lever cette
 * exception : elle ne journalise pas elle-meme, pour rester une exception
 * simple et testable independamment de l'ecriture en base.
 */
class AccesHorsPerimetre extends RuntimeException
{
    // Nommee codeMetier (et non $code) : Exception::$code existe deja en
    // natif (non readonly, type int|string heritable) — le redeclarer en
    // readonly est un fatal PHP (« Cannot redeclare non-readonly property
    // as readonly »).
    public readonly string $codeMetier;

    public function __construct(string $codeMetier = 'RG-06')
    {
        parent::__construct('Filiale hors de votre perimetre.');

        $this->codeMetier = $codeMetier;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->codeMetier,
        ], 403);
    }
}
