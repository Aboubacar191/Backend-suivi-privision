<?php

namespace Modules\Core\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * ARCHI-L2 § standards.enveloppe_erreur — 403 metier generique, { message,
 * code }, pour les refus qui ne sont NI un conflit d'etat (409, ConflitDonnees)
 * NI une entree invalide (422). Sert notamment RG-10 : au-dela du delai
 * parametre, la modification directe d'une activite est refusee au profit
 * d'un correctif trace (code 'activite_hors_delai_modification').
 */
class RefusMetier extends RuntimeException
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
        ], 403);
    }
}
