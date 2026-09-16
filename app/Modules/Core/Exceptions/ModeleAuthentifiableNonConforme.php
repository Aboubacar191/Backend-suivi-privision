<?php

namespace Modules\Core\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * ARCHI-L1-ADDENDUM, ADR-L1-13 point (4) — RGL0-05.
 *
 * Levee par Modules\Core\Models\Scopes\FiltragePerimetreFiliale quand
 * Auth::user() ne vaut pas null mais n'implemente pas
 * Modules\Core\Contracts\ExposeFilialesAutorisees : ADR-L1-01 pose un
 * modele authentifiable UNIQUE, mais cette unicite est CONVENTIONNELLE
 * (config/auth.php, un second garde, un paquet tiers), jamais structurelle.
 * Le mode d'echec impose (standards.mode_d_echec_impose) est de se FERMER
 * ET de le DIRE : zero ligne rendue, jamais un tableau vide rendu en
 * silence (qui se confondrait avec « il n'y a pas de donnees »).
 *
 * Journalisation Log::critical faite ICI (constructeur), pas par
 * l'appelant : c'est l'exploitant qui doit pouvoir diagnostiquer une
 * mauvaise configuration d'authentification, jamais le client — le corps
 * HTTP ne porte que { message, code }.
 */
class ModeleAuthentifiableNonConforme extends RuntimeException
{
    public function __construct(string $classeFautive)
    {
        parent::__construct('Configuration d\'authentification invalide.');

        Log::critical('RGL0-05 : le modele authentifie n\'implemente pas Modules\Core\Contracts\ExposeFilialesAutorisees.', [
            'classe' => $classeFautive,
        ]);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => 'RGL0-05',
        ], 500);
    }
}
