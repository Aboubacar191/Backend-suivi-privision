<?php

namespace Modules\Core\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * RG-02, EF-7.2 — « une piste a exactement un porteur actif et zero a n
 * co-commerciaux, TOUS DE LA FILIALE DE LA PISTE ». Levee par
 * Modules\Core\Services\AffectationPiste quand l'utilisateur designe
 * n'appartient pas a la filiale de la piste (CA-33). Meme forme que
 * Modules\Core\Exceptions\EquipeHorsFiliale (422, meme famille de regle :
 * une ressource de structure hors de la filiale d'une ressource commerciale).
 */
class UtilisateurHorsFiliale extends RuntimeException
{
    public function __construct()
    {
        parent::__construct("L'utilisateur designe n'appartient pas a la filiale de la piste (RG-02).");
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'errors' => ['utilisateur_id' => [$this->getMessage()]],
        ], 422);
    }
}
