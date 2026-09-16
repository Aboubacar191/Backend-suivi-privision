<?php

namespace Modules\Core\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * ARCHI-L1 § modele_donnees « core.equipe » — « le service verifie que
 * responsable_id [et, par extension, tout membre affecte via equipe_id]
 * designe un utilisateur DE LA MEME filiale ». Levee par
 * Modules\Core\Services\ServiceUtilisateur quand l'equipe fournie
 * n'appartient pas a la filiale de l'utilisateur en cours de creation.
 *
 * render() ajoute en couche HTTP (mission S4c) : cette exception n'est pas
 * dans la liste des fichiers geles (migrations/modeles/services/policies),
 * un rendu 422 lui manquait pour atteindre le client dans l'enveloppe
 * standards.enveloppe_erreur.
 */
class EquipeHorsFiliale extends RuntimeException
{
    public function __construct()
    {
        parent::__construct("L'equipe designee n'appartient pas a la filiale de l'utilisateur.");
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'errors' => ['equipe_id' => [$this->getMessage()]],
        ], 422);
    }
}
