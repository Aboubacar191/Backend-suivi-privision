<?php

namespace Modules\Core\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * ARCHI-L1 § modele_donnees « core_equipe » — « [responsable_id] doit
 * designer un utilisateur de la meme filiale, sinon 422 ». Levee par
 * Modules\Core\Services\ServiceEquipe (couche HTTP, mission S4c) quand le
 * responsable fourni n'appartient pas a la filiale de l'equipe.
 */
class ResponsableHorsFiliale extends RuntimeException
{
    public function __construct()
    {
        parent::__construct("Le responsable designe n'appartient pas a la filiale de l'equipe.");
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'errors' => ['responsable_id' => [$this->getMessage()]],
        ], 422);
    }
}
