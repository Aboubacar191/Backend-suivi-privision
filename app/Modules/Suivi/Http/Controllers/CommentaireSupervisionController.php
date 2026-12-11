<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Piste;
use Modules\Suivi\Http\Requests\EcritureCommentaireSupervisionRequest;
use Modules\Suivi\Http\Resources\CommentaireSupervisionResource;
use Modules\Suivi\Models\CommentaireSupervision as CommentaireSupervisionModele;
use Modules\Suivi\Services\CommentaireSupervision as ServiceCommentaireSupervision;

/**
 * Mission BACKEND-suivi (13/10/2026), Partie 2 — GET/POST /suivi/pistes/{id}/
 * commentaires-supervision (EF-13.1 non numerotee). PLACEMENT : SOUS
 * module:suivi (prefixe v1/suivi), MEME PATRON QUE
 * Modules\Suivi\Http\Controllers\SpectrePisteController/CouvertureController
 * — une ressource qui PORTE SUR UNE core_piste mais qui N'EXISTE QUE POUR LE
 * CRM GROUPE (suivi_commentaire_supervision, pas core) ne vit PAS dans le
 * groupe de routes toujours-vendu de core (/v1/pistes/{id}/...) : elle y
 * serait accessible en installation « Pilocom seul », ce que le schema
 * (table du module suivi) interdit. DIVERGENCE SIGNALEE par rapport au
 * chemin /pistes/{id}/commentaires-supervision esquisse par la mission :
 * /suivi/pistes/{id}/commentaires-supervision est le chemin REELLEMENT
 * cable, voir le rapport de livraison.
 *
 * CONTROLEUR MINCE (CLAUDE.md § 2) : RECOIT, DELEGUE a
 * Modules\Suivi\Services\CommentaireSupervision::publier(), RENVOIE une
 * Resource. Aucune requete, aucun calcul ici.
 */
class CommentaireSupervisionController extends ControllerAbstrait
{
    public function __construct(private readonly ServiceCommentaireSupervision $service) {}

    public function index(Request $request, int $pisteId): JsonResponse
    {
        $piste = Piste::query()->findOrFail($pisteId);

        $this->authorize('viewAny', [CommentaireSupervisionModele::class, $piste]);

        $commentaires = CommentaireSupervisionModele::query()
            ->where('piste_id', $piste->getKey())
            ->with('auteur')
            ->orderBy('created_at')
            ->get();

        // ENVELOPPE { data: [...] } SANS bloc meta, MEME PATRON QUE
        // Modules\Suivi\Http\Controllers\SpectrePisteController::show() —
        // EnsembleCommentairesSupervision (API-L3), calque sur EnsembleSpectre :
        // un journal de commentaires par piste est borne par nature, pas de
        // pagination a inventer.
        return response()->json(['data' => CommentaireSupervisionResource::collection($commentaires)]);
    }

    public function store(EcritureCommentaireSupervisionRequest $request, int $pisteId): JsonResponse
    {
        $piste = Piste::query()->findOrFail($pisteId);

        $this->authorize('create', [CommentaireSupervisionModele::class, $piste]);

        $commentaire = $this->service->publier(
            $piste,
            $this->utilisateurCourant($request),
            $request->validated('texte'),
        );

        $commentaire->loadMissing('auteur');

        return (new CommentaireSupervisionResource($commentaire))->response()->setStatusCode(201);
    }
}
