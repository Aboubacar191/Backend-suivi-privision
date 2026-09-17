<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Requests\ChangementPorteurPisteRequest;
use Modules\Core\Http\Requests\ChangementStatutPisteRequest;
use Modules\Core\Http\Requests\EcripturePisteRequest;
use Modules\Core\Http\Requests\EcriturePistePartielleRequest;
use Modules\Core\Http\Resources\PisteDetailleeResource;
use Modules\Core\Http\Resources\PisteResource;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\ServicePiste;
use Modules\Core\Services\TransitionStatutPiste;

/**
 * API-L2 tag Pistes — GET/POST /pistes, GET/PATCH /pistes/{id},
 * POST /pistes/{id}/statut, POST /pistes/{id}/porteur. RG-02, RG-13, RG-16,
 * RG-22, CA-33, CA-40. Contrôleur mince, la logique vit dans
 * Modules\Core\Services\ServicePiste et Modules\Core\Services\TransitionStatutPiste
 * (le second appele, jamais reecrit).
 */
class PisteController extends ControllerAbstrait
{
    public function __construct(
        private readonly ServicePiste $service,
        private readonly TransitionStatutPiste $transitions,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Piste::class);

        // 'archive' n'est PAS valide par une regle 'boolean' Laravel : elle
        // n'accepte que {true,false,0,1,'0','1'}, pas les chaines de
        // requete usuelles envoyees par un client HTTP. $request->boolean()
        // (ci-dessous) les interprete correctement.
        $request->validate([
            'statut' => ['sometimes', 'string', 'in:qualification,en_cours,offre_emise,negociation,gagnee,perdue,abandonnee,veille'],
            'porteur_id' => ['sometimes', 'integer', 'min:1'],
            'tiers_id' => ['sometimes', 'integer', 'min:1'],
            'q' => ['sometimes', 'string', 'max:120'],
        ]);

        $page = $this->service->liste(
            $this->utilisateurCourant($request),
            $request->query('statut'),
            ($id = $request->integer('porteur_id')) > 0 ? $id : null,
            ($id = $request->integer('tiers_id')) > 0 ? $id : null,
            $request->boolean('archive'),
            $request->query('q'),
            $this->parPage($request),
        );

        $page->getCollection()->loadMissing(['tiers', 'porteur']);

        return $this->paginee($page, PisteResource::class, $request);
    }

    public function store(EcripturePisteRequest $request): JsonResponse
    {
        $this->authorize('create', Piste::class);

        $piste = $this->service->creer(
            $request->validated(),
            (int) $this->utilisateurCourant($request)->filiale_id,
            $this->utilisateurCourant($request),
        );

        $piste->loadMissing(['tiers', 'origineContact', 'motif', 'porteur']);

        return (new PisteResource($piste))->response()->setStatusCode(201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $piste = Piste::query()->findOrFail($id);

        $this->authorize('view', $piste);

        $piste->load([
            'tiers', 'origineContact', 'motif', 'porteur',
            'affectationsActives.utilisateur',
            'categoriesSolution.categorieSolution',
            'historiqueStatuts' => fn ($requete) => $requete->with(['motif', 'auteur'])->orderByDesc('date'),
        ]);
        $piste->loadCount(['devis as nb_devis', 'activites as nb_activites']);

        return (new PisteDetailleeResource($piste))->response();
    }

    public function update(EcriturePistePartielleRequest $request, int $id): JsonResponse
    {
        $piste = Piste::query()->findOrFail($id);

        $this->authorize('update', $piste);

        $piste = $this->service->modifier($piste, $request->validated(), $this->utilisateurCourant($request));
        $piste->loadMissing(['tiers', 'origineContact', 'motif', 'porteur']);

        return (new PisteResource($piste))->response();
    }

    public function changerStatut(ChangementStatutPisteRequest $request, int $id): JsonResponse
    {
        $piste = Piste::query()->findOrFail($id);

        $this->authorize('changerStatut', $piste);

        $piste = $this->transitions->changer(
            $piste,
            $request->validated('statut'),
            $this->utilisateurCourant($request),
            ($motifId = $request->integer('motif_id')) > 0 ? $motifId : null,
            $request->input('commentaire'),
        );

        $piste->loadMissing(['tiers', 'origineContact', 'motif', 'porteur']);

        return (new PisteResource($piste))->response();
    }

    public function changerPorteur(ChangementPorteurPisteRequest $request, int $id): JsonResponse
    {
        $piste = Piste::query()->findOrFail($id);

        $this->authorize('changerPorteur', $piste);

        $nouveauPorteur = Utilisateur::query()->findOrFail($request->validated('porteur_id'));

        $piste = $this->service->changerPorteur(
            $piste,
            $nouveauPorteur,
            $request->boolean('transferer_co_commerciaux', true),
            $this->utilisateurCourant($request),
        );

        $piste->loadMissing(['tiers', 'origineContact', 'motif', 'porteur']);

        return (new PisteResource($piste))->response();
    }
}
