<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Tiers;
use Modules\Suivi\Http\Requests\DecisionDemandeAttributionRequest;
use Modules\Suivi\Http\Requests\EcritureDemandeAttributionRequest;
use Modules\Suivi\Http\Resources\DemandeAttributionResource;
use Modules\Suivi\Models\DemandeAttribution as DemandeAttributionModele;
use Modules\Suivi\Services\DemandeAttribution as DemandeAttributionService;

/**
 * API-L3 tag Portefeuilles — GET/POST /suivi/demandes-attribution,
 * POST /suivi/demandes-attribution/{id}/decision. ARB-L3-06, EF-5.7, RG-29.
 * Controleur MINCE : delegue a Modules\Suivi\Services\DemandeAttribution
 * (deja livre) et DemandeAttributionPolicy (deja livree). Le controleur ne
 * decide rien : ::approuver()/::refuser() portent seuls les trois regles
 * (demandeur non decideur, demande encore en attente, pose simultanee de
 * statut/decideur_id/decide_at).
 */
class DemandeAttributionController extends ControllerAbstrait
{
    public function __construct(private readonly DemandeAttributionService $service) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', DemandeAttributionModele::class);

        $request->validate([
            'statut' => ['sometimes', 'string', 'in:en_attente,approuvee,refusee'],
            'type' => ['sometimes', 'string', 'in:attribution_compte,ouverture_piste'],
            'demandeur_id' => ['sometimes', 'integer', 'min:1'],
            'tiers_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $requete = DemandeAttributionModele::visiblesPar($this->utilisateurCourant($request))
            ->with(['tiers', 'demandeur', 'decideur']);

        if (($statut = $request->query('statut')) !== null) {
            $requete->where('statut', $statut);
        }

        if (($type = $request->query('type')) !== null) {
            $requete->where('type', $type);
        }

        if (($demandeurId = $request->integer('demandeur_id')) > 0) {
            // Hors perimetre : page vide, jamais 403 (meme regle que
            // commercial_id sur GET /suivi/affectations).
            $requete->where('demandeur_id', $demandeurId);
        }

        if (($tiersId = $request->integer('tiers_id')) > 0) {
            $requete->where('tiers_id', $tiersId);
        }

        // Tri IMPOSE (API-L3) : 'en_attente' D'ABORD, puis created_at
        // CROISSANT — ORDER BY (statut = 'en_attente') DESC, created_at ASC.
        $page = $requete
            ->orderByRaw("(statut = 'en_attente') DESC")
            ->orderBy('created_at')
            ->paginate($this->parPage($request));

        return $this->paginee($page, DemandeAttributionResource::class, $request);
    }

    public function store(EcritureDemandeAttributionRequest $request): JsonResponse
    {
        $this->authorize('create', DemandeAttributionModele::class);

        $tiers = Tiers::query()->findOrFail($request->validated('tiers_id'));

        $demande = $this->service->demander(
            $tiers,
            $this->utilisateurCourant($request),
            $request->validated('type', 'attribution_compte'),
            $request->validated('role_demande'),
            $request->validated('justification'),
        );

        $demande->loadMissing(['tiers', 'demandeur']);

        return (new DemandeAttributionResource($demande))->response()->setStatusCode(201);
    }

    public function decision(DecisionDemandeAttributionRequest $request, int $id): JsonResponse
    {
        $demande = DemandeAttributionModele::query()->findOrFail($id);

        $this->authorize('decider', $demande);

        $auteur = $this->utilisateurCourant($request);
        $motif = $request->validated('motif_decision');

        $demande = $request->validated('decision') === 'approuvee'
            ? $this->service->approuver($demande, $auteur, $motif)
            : $this->service->refuser($demande, $auteur, $motif);

        $demande->loadMissing(['tiers', 'demandeur', 'decideur']);

        return (new DemandeAttributionResource($demande))->response();
    }
}
