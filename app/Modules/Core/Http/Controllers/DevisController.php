<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Requests\EcritureDevisRequest;
use Modules\Core\Http\Requests\EmissionDevisRequest;
use Modules\Core\Http\Requests\ReponseDevisRequest;
use Modules\Core\Http\Resources\DevisResource;
use Modules\Core\Models\Devis;
use Modules\Core\Services\ReponseDevis;
use Modules\Core\Services\ServiceDevis;
use Modules\Core\Services\StockageBonAccord;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * API-L2 tag Devis — GET/POST /devis, GET /devis/{id},
 * POST /devis/{id}/emettre, POST /devis/{id}/reponse. RG-13, RG-16, RG-22,
 * CA-35, ADR-L2-05. EN-TETE SEUL : aucune lecture ni ecriture de
 * suivi.ligne_devis (CLAUDE.md § 1).
 */
class DevisController extends ControllerAbstrait
{
    public function __construct(
        private readonly ServiceDevis $service,
        private readonly ReponseDevis $reponse,
        private readonly StockageBonAccord $stockage,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Devis::class);

        $request->validate([
            'statut' => ['sometimes', 'string', 'in:brouillon,en_validation,valide,emis,accepte,refuse,expire,remplace'],
            'piste_id' => ['sometimes', 'integer', 'min:1'],
            'du' => ['sometimes', 'date'],
            'au' => ['sometimes', 'date', 'after_or_equal:du'],
        ]);

        $query = Devis::query()->with('contactDestinataire');

        if (($statut = $request->query('statut')) !== null) {
            $query->where('statut', $statut);
        }

        if (($pisteId = $request->integer('piste_id')) > 0) {
            $query->where('piste_id', $pisteId);
        }

        if ($request->filled('du')) {
            $query->whereDate('date_emission', '>=', (string) $request->query('du'));
        }

        if ($request->filled('au')) {
            $query->whereDate('date_emission', '<=', (string) $request->query('au'));
        }

        $page = $query->orderByDesc('id')->paginate($this->parPage($request));

        return $this->paginee($page, DevisResource::class, $request);
    }

    public function store(EcritureDevisRequest $request): JsonResponse
    {
        $this->authorize('create', Devis::class);

        $devis = $this->service->creer(
            $request->validated(),
            (int) $this->utilisateurCourant($request)->filiale_id,
            $this->utilisateurCourant($request),
        );

        $devis->loadMissing('contactDestinataire');

        return (new DevisResource($devis))->response()->setStatusCode(201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $devis = Devis::query()->with('contactDestinataire')->findOrFail($id);

        $this->authorize('view', $devis);

        return (new DevisResource($devis))->response();
    }

    public function emettre(EmissionDevisRequest $request, int $id): JsonResponse
    {
        $devis = Devis::query()->findOrFail($id);

        $this->authorize('emettre', $devis);

        $devis = $this->service->emettre(
            $devis,
            $request->validated('mode_remise'),
            $request->input('date_emission'),
            $this->utilisateurCourant($request),
        );
        $devis->loadMissing('contactDestinataire');

        return (new DevisResource($devis))->response();
    }

    public function reponse(ReponseDevisRequest $request, int $id): JsonResponse
    {
        $devis = Devis::query()->findOrFail($id);

        $this->authorize('repondre', $devis);

        $devis = $this->reponse->repondre(
            $devis,
            $request->validated('reponse'),
            $this->utilisateurCourant($request),
            $request->input('date'),
            $request->file('bon_accord'),
        );

        $devis->loadMissing('contactDestinataire');

        return (new DevisResource($devis))->response();
    }

    /**
     * API-L2, extension x-livraison-bon-accord (hors de `paths` a dessein,
     * voir le contrat) — GET /api/v1/devis/{id}/bon-accord. Point de
     * livraison de l'URL signee rendue par Devis.bon_accord_url.
     *
     * ACCES : middleware 'signed' SEUL, POSE SUR LA ROUTE (routes/api.php),
     * SANS auth:sanctum ni contexte.filiale — c'est la raison d'etre de
     * l'URL signee, permettre au navigateur d'y acceder sans en-tete
     * Authorization. Illuminate\Routing\Middleware\ValidateSignature rend
     * deja 403 pour une signature invalide ou expiree AVANT d'atteindre
     * cette methode.
     *
     * LA POLICY EST DEJA VERIFIEE AU MOMENT DE LA GENERATION de l'URL, sous
     * Global Scope (DevisResource, appelee uniquement apres
     * $this->authorize(...) dans index/show/store/emettre/reponse
     * ci-dessus) : cette methode ne revalide RIEN de plus, l'URL porte pour
     * 15 minutes un droit deja verifie. Aucun Global Scope de filiale n'est
     * applicable ici de toute facon : Auth::user() vaut null sur cette
     * route non authentifiee (Modules\Core\Models\Scopes\
     * FiltragePerimetreFiliale se desactive alors, RGL0-05).
     *
     * NE REND JAMAIS bon_accord_path : ni en-tete, ni corps d'erreur.
     */
    public function bonAccord(Request $request, int $id): BinaryFileResponse
    {
        $devis = Devis::query()->find($id);

        abort_if($devis === null || $devis->bon_accord_path === null, 404);

        abort_unless($this->stockage->existe($devis->bon_accord_path), 404);

        $nomTelecharge = sprintf(
            'bon-pour-accord-devis-%d.%s',
            $devis->getKey(),
            pathinfo($devis->bon_accord_path, PATHINFO_EXTENSION),
        );

        return response()->download($this->stockage->chemin($devis->bon_accord_path), $nomTelecharge);
    }
}
