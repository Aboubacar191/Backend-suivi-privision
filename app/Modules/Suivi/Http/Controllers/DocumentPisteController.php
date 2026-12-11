<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Suivi\Http\Requests\EcritureDocumentPisteRequest;
use Modules\Suivi\Http\Resources\DocumentPisteResource;
use Modules\Suivi\Models\DocumentPiste as ModeleDocumentPiste;
use Modules\Suivi\Models\SolutionExistante;
use Modules\Suivi\Services\DocumentPiste as ServiceDocumentPiste;
use Modules\Suivi\Services\StockageDocumentPiste;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Decision LLM Council D1 (16/11/2026) — GED Piste & Tiers.
 *
 * Controleur mince (CLAUDE.md § 2) : delegue a Modules\Suivi\Services\
 * DocumentPiste et Modules\Suivi\Services\StockageDocumentPiste.
 */
class DocumentPisteController extends ControllerAbstrait
{
    public function __construct(
        private readonly ServiceDocumentPiste $service,
        private readonly StockageDocumentPiste $stockage,
    ) {}

    public function indexParPiste(int $pisteId): JsonResponse
    {
        $piste = Piste::query()->findOrFail($pisteId);

        $this->authorize('viewAny', [ModeleDocumentPiste::class, $piste]);

        $documents = $this->service->listerPourPiste($piste);

        return response()->json(['data' => DocumentPisteResource::collection($documents)]);
    }

    /**
     * Continuite documentaire Piste -> Tiers (angle mort identifie par le
     * LLM Council) : permet de consulter tous les documents des pistes du
     * tiers directement depuis la fiche Tiers. Meme regime d'autorisation que
     * SolutionExistanteController::index() (detention du compte OU piste
     * active chez ce tiers).
     */
    public function indexParTiers(int $tiersId): JsonResponse
    {
        $tiers = Tiers::query()->findOrFail($tiersId);

        $this->authorize('view', new SolutionExistante([
            'tiers_id' => $tiers->getKey(),
            'filiale_id' => $tiers->filiale_id,
        ]));

        $documents = $this->service->listerPourTiers($tiers);

        return response()->json(['data' => DocumentPisteResource::collection($documents)]);
    }

    public function store(EcritureDocumentPisteRequest $request, int $pisteId): JsonResponse
    {
        $piste = Piste::query()->findOrFail($pisteId);

        $this->authorize('create', [ModeleDocumentPiste::class, $piste]);

        $document = $this->service->televerser(
            $piste,
            $request->file('fichier'),
            $this->utilisateurCourant($request),
        );

        $document->loadMissing('createur');

        return (new DocumentPisteResource($document))->response()->setStatusCode(201);
    }

    public function archiver(Request $request, int $id): JsonResponse
    {
        $document = ModeleDocumentPiste::query()->with('piste')->findOrFail($id);

        $this->authorize('archiver', $document);

        $document = $this->service->archiver($document, $this->utilisateurCourant($request));
        $document->loadMissing('createur');

        return (new DocumentPisteResource($document))->response();
    }

    /**
     * Point de livraison signe, route nommee 'suivi.documents.telecharger'
     * sous ['auth:sanctum', 'signed'] (SEC-L4-01, ET-09).
     */
    public function telecharger(int $id): StreamedResponse
    {
        $document = ModeleDocumentPiste::query()->with('piste')->find($id);

        abort_if($document === null || $document->archive, 404);

        $this->authorize('view', $document);

        abort_unless($this->stockage->existe($document->chemin), 404);

        return Storage::disk($this->stockage->nomDisque())->download(
            $document->chemin,
            $document->nom_original,
            ['Content-Type' => $document->mime_type]
        );
    }
}
