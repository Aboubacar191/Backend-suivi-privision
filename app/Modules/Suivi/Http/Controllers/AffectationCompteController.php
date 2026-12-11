<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Core\Rules\BooleenRequete;
use Modules\Suivi\Http\Requests\ClotureAffectationRequest;
use Modules\Suivi\Http\Requests\EcritureAffectationLotRequest;
use Modules\Suivi\Http\Requests\ReaffectationAffectationRequest;
use Modules\Suivi\Http\Resources\AffectationResource;
use Modules\Suivi\Models\AffectationCompte as AffectationCompteModele;
use Modules\Suivi\Services\AffectationCompte as AffectationCompteService;

/**
 * API-L3 tag Portefeuilles — GET/POST /suivi/affectations,
 * POST /suivi/affectations/{id}/reaffecter,
 * POST /suivi/affectations/{id}/cloturer. RG-27, RG-28, RG-22, ADR-L3-05.
 * Controleur MINCE : delegue integralement a
 * Modules\Suivi\Services\AffectationCompte (deja livre, jamais reecrit) et a
 * AffectationComptePolicy (deja livree). Aucune requete base ici au-dela du
 * filtrage de LISTE (meme convention que
 * Modules\Core\Http\Controllers\DevisController::index / PisteController::index).
 */
class AffectationCompteController extends ControllerAbstrait
{
    public function __construct(private readonly AffectationCompteService $service) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', AffectationCompteModele::class);

        $request->validate([
            'commercial_id' => ['sometimes', 'integer', 'min:1'],
            'statut' => ['sometimes', 'string', 'in:affectee,en_prospection,piste_ouverte,cloturee_succes,cloturee_sans_suite,reaffectee'],
            'actives' => ['sometimes', new BooleenRequete],
            'tiers_id' => ['sometimes', 'integer', 'min:1'],
            // Audit du 2026-12-03 (écran /filiale/comptes/assignation,
            // décision utilisateur explicite) — même levée de la
            // restriction d'équipe qu'en LECTURE SEULE sur
            // Modules\Core\Http\Controllers\TiersController::index() : le
            // responsable voit l'affectation active de toute sa filiale.
            // Écrire (store/reaffecter/cloturer) reste équipe-borné
            // (AffectationComptePolicy).
            'perimetre' => ['sometimes', 'string', 'in:equipe,filiale'],
        ]);

        $utilisateurCourant = $this->utilisateurCourant($request);

        $requete = ($request->query('perimetre') === 'filiale'
            && RolesCumules::unRoleParmi($utilisateurCourant, ['responsable_commercial'])
            && ! RolesCumules::unRoleParmi($utilisateurCourant, ['dg_filiale', 'dirigeant_groupe', 'admin_groupe']))
            ? AffectationCompteModele::query()
            : AffectationCompteModele::visiblesPar($utilisateurCourant);

        $requete->with(['tiers', 'commercial', 'affectePar']);

        if (($commercialId = $request->integer('commercial_id')) > 0) {
            // Une valeur hors perimetre ne rend pas 403 : le Global Scope et
            // visiblesPar() la rendent simplement invisible (page vide).
            $requete->where('commercial_id', $commercialId);
        }

        if (($statut = $request->query('statut')) !== null) {
            $requete->where('statut', $statut);
        }

        // 'actives' RESTREINT 'statut', il ne l'elargit jamais (API-L3).
        if ($request->has('actives')) {
            if ($request->boolean('actives')) {
                $requete->actives();
            } else {
                $requete->whereIn('statut', AffectationCompteModele::STATUTS_TERMINAUX);
            }
        }

        if (($tiersId = $request->integer('tiers_id')) > 0) {
            $requete->where('tiers_id', $tiersId);
        }

        $page = $requete->orderByDesc('created_at')->paginate($this->parPage($request));

        return $this->paginee($page, AffectationResource::class, $request);
    }

    public function store(EcritureAffectationLotRequest $request): JsonResponse
    {
        $this->authorize('create', AffectationCompteModele::class);

        $commercial = Utilisateur::query()->findOrFail($request->validated('commercial_id'));

        $creees = $this->service->affecter(
            $request->validated('tiers_id'),
            $commercial,
            $this->utilisateurCourant($request),
            $request->validated('objectif'),
            $request->validated('echeance'),
            $request->validated('montant_potentiel'),
            $request->validated('priorite', 'normale'),
            $request->validated('consignes'),
        );

        collect($creees)->each(fn (AffectationCompteModele $affectation) => $affectation->loadMissing(['tiers', 'commercial', 'affectePar']));

        return response()->json(['data' => AffectationResource::collection($creees)], 201);
    }

    public function reaffecter(ReaffectationAffectationRequest $request, int $id): JsonResponse
    {
        $affectation = AffectationCompteModele::query()->findOrFail($id);

        $this->authorize('reaffecter', $affectation);

        $nouveauCommercial = Utilisateur::query()->findOrFail($request->validated('commercial_id'));

        $nouvelle = $this->service->reaffecter(
            $affectation,
            $nouveauCommercial,
            $this->utilisateurCourant($request),
            $request->boolean('transferer_pistes'),
            $request->validated('motif'),
        );

        $nouvelle->loadMissing(['tiers', 'commercial', 'affectePar']);

        return (new AffectationResource($nouvelle))->response();
    }

    public function cloturer(ClotureAffectationRequest $request, int $id): JsonResponse
    {
        $affectation = AffectationCompteModele::query()->findOrFail($id);

        $this->authorize('update', $affectation);

        $affectation = $this->service->cloturer(
            $affectation,
            $request->validated('resultat'),
            $this->utilisateurCourant($request),
            $request->validated('motif'),
        );

        $affectation->loadMissing(['tiers', 'commercial', 'affectePar']);

        return (new AffectationResource($affectation))->response();
    }
}
