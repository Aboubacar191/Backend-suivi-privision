<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Services\PlanningHebdomadaire;

/**
 * Decision LLM Council D2 (16/11/2026) — GET /suivi/planning/semaine.
 *
 * Controleur mince (CLAUDE.md § 2) : valide les parametres de requete,
 * autorise via PlanningPolicy::voirSemaine() (meme patron que
 * TableauDeBordController::commercial()), et delegue a
 * Modules\Suivi\Services\PlanningHebdomadaire::semaine().
 */
class PlanningController extends ControllerAbstrait
{
    public function __construct(private readonly PlanningHebdomadaire $service) {}

    public function semaine(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $donnees = $request->validate([
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'commercial_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $sujet = isset($donnees['commercial_id'])
            ? Utilisateur::query()->find((int) $donnees['commercial_id'])
            : $utilisateur;

        $this->authorize('voirSemaine', [PlanningHebdomadaire::class, $sujet]);

        if ($sujet === null) {
            throw new AuthorizationException;
        }

        $filiale = $this->resoudreFilialeContexte($request, $utilisateur, $sujet);
        $dateReference = isset($donnees['date'])
            ? Carbon::parse((string) $donnees['date'])
            : Carbon::now();

        return response()->json($this->service->semaine($sujet, $filiale, $dateReference));
    }

    private function resoudreFilialeContexte(Request $request, Utilisateur $appelant, Utilisateur $sujet): Filiale
    {
        $entete = $request->header('X-Filiale-Id');

        if (is_string($entete) && ctype_digit($entete)) {
            $filiale = Filiale::query()->find((int) $entete);
            if ($filiale !== null) {
                return $filiale;
            }
        }

        $filialeId = $sujet->filiale_id ?? $appelant->filiale_id;

        return Filiale::query()->findOrFail($filialeId);
    }
}
