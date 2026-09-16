<?php

namespace Modules\Core\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * ARCHI-L1 § standards.enveloppe_erreur (409) — conflit metier generique,
 * { message, code }, code portant l'identifiant de regle du CDC (jamais un
 * code technique). Utilisee pour EF-1.1 (filiale portant encore des
 * utilisateurs actifs), EF-1.3 (e-mail deja pris) et EF-2.1 a EF-2.5
 * (libelle de referentiel deja utilise dans la filiale) — cf. couche HTTP,
 * mission S4c.
 */
class ConflitDonnees extends RuntimeException
{
    public function __construct(public readonly string $codeMetier, string $message)
    {
        parent::__construct($message);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->codeMetier,
        ], 409);
    }
}
