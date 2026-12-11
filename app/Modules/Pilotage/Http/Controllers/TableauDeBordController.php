<?php

namespace Modules\Pilotage\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Http\Controllers\Concerns\ResoutJeuHypotheses;
use Modules\Pilotage\Http\Resources\EvolutionMensuelleResource;
use Modules\Pilotage\Http\Resources\TableauBordCommercialPilotageResource;
use Modules\Pilotage\Http\Resources\TableauBordDirectionPilotageResource;
use Modules\Pilotage\Http\Resources\TableauBordResponsablePilotageResource;
use Modules\Pilotage\Services\CycleVieJeuHypotheses;
use Modules\Pilotage\Services\SynthesePdf;
use Modules\Pilotage\Services\TableauDeBord;

/**
 * API-L7 tag « Tableaux de bord pilotage » — GET /pilotage/tableaux-de-bord/
 * commercial (EF-P8.1), /responsable (EF-P8.2), /direction (EF-P8.3) et
 * GET /pilotage/evolution-mensuelle (EF-P8.5). SOUS LE MEME GROUPE que le
 * reste du module pilotage : ['auth:sanctum', 'module:pilotage',
 * 'contexte.filiale'] (routes/api.php) — /pilotage/previsions/groupe
 * (EF-P8.4) reste dans Modules\Pilotage\Http\Controllers\PrevisionsController,
 * SOUS LE GROUPE DEDIE 'module.consolide:pilotage'.
 *
 * CONTROLEUR MINCE (CLAUDE.md § 2) : aucune requete base, aucun calcul —
 * delegue integralement a Modules\Pilotage\Services\TableauDeBord.
 */
class TableauDeBordController extends ControllerAbstrait
{
    use ResoutJeuHypotheses;

    public function __construct(
        private readonly TableauDeBord $service,
        private readonly CycleVieJeuHypotheses $cycleVie,
        private readonly SynthesePdf $synthesePdf,
    ) {}

    /**
     * API-L7 operationId=tableauDeBordCommercialPilotage — ARB-L7-09 :
     * ?commercial_id est un SUJET, pas un filtre.
     */
    public function commercial(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $donnees = $request->validate([
            'commercial_id' => ['sometimes', 'integer', 'min:1'],
            'jeu_id' => ['sometimes', 'integer', 'min:1'],
            'categorie_solution_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $sujet = isset($donnees['commercial_id'])
            ? Utilisateur::query()->find($donnees['commercial_id'])
            : $utilisateur;

        $this->authorize('voirCommercial', [TableauDeBord::class, $sujet]);

        if ($sujet === null) {
            // INATTEIGNABLE A L'EXECUTION (meme garde de narrowing que
            // Modules\Suivi\Http\Controllers\TableauDeBordController::
            // commercial() : authorize() a deja leve pour un sujet null).
            throw new AuthorizationException;
        }

        $jeu = $this->resoudreJeuPourLecture($this->cycleVie, $donnees['jeu_id'] ?? null);

        $filtres = [
            'jeu_id' => $donnees['jeu_id'] ?? null,
            'categorie_solution_id' => isset($donnees['categorie_solution_id']) ? (int) $donnees['categorie_solution_id'] : null,
        ];

        $resultat = $this->service->commercial($sujet, $jeu->filiale, $jeu, $filtres);

        return (new TableauBordCommercialPilotageResource($resultat))->response();
    }

    /**
     * API-L7 operationId=tableauDeBordResponsablePilotage — ?equipe_id et
     * ?commercial_id sont ici des FILTRES.
     */
    public function responsable(Request $request): JsonResponse
    {
        $this->authorize('voirEquipe', TableauDeBord::class);

        $utilisateur = $this->utilisateurCourant($request);

        $donnees = $request->validate([
            'jeu_id' => ['sometimes', 'integer', 'min:1'],
            'equipe_id' => ['sometimes', 'integer', 'min:1'],
            'commercial_id' => ['sometimes', 'integer', 'min:1'],
            'categorie_solution_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $jeu = $this->resoudreJeuPourLecture($this->cycleVie, $donnees['jeu_id'] ?? null);

        $filtres = [
            'jeu_id' => $donnees['jeu_id'] ?? null,
            'equipe_id' => isset($donnees['equipe_id']) ? (int) $donnees['equipe_id'] : null,
            'commercial_id' => isset($donnees['commercial_id']) ? (int) $donnees['commercial_id'] : null,
            'categorie_solution_id' => isset($donnees['categorie_solution_id']) ? (int) $donnees['categorie_solution_id'] : null,
        ];

        $resultat = $this->service->responsable($utilisateur, $jeu->filiale, $jeu, $filtres);

        return (new TableauBordResponsablePilotageResource($resultat))->response();
    }

    /**
     * API-L7 operationId=tableauDeBordDirectionPilotage — dg_filiale et
     * dirigeant_groupe SEULS (responsable_commercial deliberement exclu).
     */
    public function direction(Request $request): JsonResponse
    {
        $this->authorize('voirDirection', TableauDeBord::class);

        $donnees = $request->validate([
            'jeu_id' => ['sometimes', 'integer', 'min:1'],
            'categorie_solution_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $jeu = $this->resoudreJeuPourLecture($this->cycleVie, $donnees['jeu_id'] ?? null);

        $filtres = [
            'jeu_id' => $donnees['jeu_id'] ?? null,
            'categorie_solution_id' => isset($donnees['categorie_solution_id']) ? (int) $donnees['categorie_solution_id'] : null,
        ];

        $resultat = $this->service->direction($jeu->filiale, $jeu, $filtres);

        return (new TableauBordDirectionPilotageResource($resultat))->response();
    }

    /**
     * API-L7 operationId=telechargerSyntheseDirectionPdf — AJOUTE le
     * 2026-10-05 (ecran « Synthese PDF », decision utilisateur). MEME
     * POLICY, MEME RESOLUTION DE JEU, MEMES FILTRES que direction()
     * ci-dessus : seule la sortie differe (PDF binaire, jamais reecrite
     * depuis une seconde source — Modules\Pilotage\Services\SynthesePdf
     * appelle le MEME TableauDeBord::direction()).
     */
    public function directionPdf(Request $request): Response
    {
        $this->authorize('voirDirection', TableauDeBord::class);

        $donnees = $request->validate([
            'jeu_id' => ['sometimes', 'integer', 'min:1'],
            'categorie_solution_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $jeu = $this->resoudreJeuPourLecture($this->cycleVie, $donnees['jeu_id'] ?? null);

        $filtres = [
            'jeu_id' => $donnees['jeu_id'] ?? null,
            'categorie_solution_id' => isset($donnees['categorie_solution_id']) ? (int) $donnees['categorie_solution_id'] : null,
        ];

        /** @var Filiale $filiale */
        $filiale = $jeu->filiale;

        return $this->synthesePdf->direction(
            $filiale,
            $jeu,
            $filtres,
            $this->utilisateurCourant($request)->getKey(),
            $request->ip(),
        );
    }

    /**
     * API-L7 operationId=consulterEvolutionMensuelle — LE JEU EST RESOLU
     * AVANT LA POLICY (Modules\Pilotage\Policies\TableauDeBordPolicy::
     * voirEvolution() en depend, meme patron que JeuHypothesesPolicy::view()).
     */
    public function evolutionMensuelle(Request $request): JsonResponse
    {
        $donnees = $request->validate([
            'jeu_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $jeu = $this->resoudreJeuPourLecture($this->cycleVie, $donnees['jeu_id'] ?? null);

        $this->authorize('voirEvolution', [TableauDeBord::class, $jeu]);

        $resultat = $this->service->evolutionMensuelle($jeu->filiale, $jeu);

        return (new EvolutionMensuelleResource($resultat))->response();
    }
}
