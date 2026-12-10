<?php

namespace Modules\Pilotage\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Pilotage\Http\Requests\EcritureGrilleScoringRequest;
use Modules\Pilotage\Http\Resources\BaremeResource;
use Modules\Pilotage\Models\GrilleScoring;
use Modules\Pilotage\Services\VersionGrille;

/**
 * API-L5 tag « Baremes » — POST /pilotage/baremes/scoring (EF-P4.1, EF-P4.2,
 * RG-P06). Controleur MINCE : delegue integralement a
 * Pilotage\Services\VersionGrille::creerBrouillon (deja livre, jamais
 * reecrit) et a GrilleScoringPolicy (deja livree). traduireConflitUnicite()
 * vient de ControllerAbstrait (TraduitConflitsBaseDeDonnees deja applique
 * la, pas de second `use` necessaire ici).
 */
class GrilleScoringController extends ControllerAbstrait
{
    public function __construct(private readonly VersionGrille $service) {}

    public function store(EcritureGrilleScoringRequest $request): JsonResponse
    {
        $this->authorize('create', GrilleScoring::class);

        $auteur = $this->utilisateurCourant($request);

        // M-07 (audit Pilotage du 2026-12-10) : meme garde que
        // BaremeEntreeController — uq_grille_scoring_version protege deja
        // l'integrite, il ne manquait que la traduction en conflit metier.
        $grille = $this->traduireConflitUnicite(
            fn () => $this->service->creerBrouillon(
                (int) $auteur->filiale_id,
                $auteur,
                $request->validated('criteres'),
            ),
            'version_concurrente',
            'Une autre version de cette grille vient d\'etre creee pour cette filiale. Rechargez la page et reessayez.',
        );

        $grille->load(['criteres.options', 'auteur']);

        return (new BaremeResource($grille))->response()->setStatusCode(201);
    }
}
