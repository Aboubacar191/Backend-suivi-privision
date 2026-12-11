<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Http\Requests\EcritureUtilisateurPartielleRequest;
use Modules\Core\Http\Requests\EcritureUtilisateurRequest;
use Modules\Core\Http\Resources\IndicateursGroupeUtilisateursResource;
use Modules\Core\Http\Resources\ResultatDesactivationResource;
use Modules\Core\Http\Resources\UtilisateurResource;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\DesactivationUtilisateur;
use Modules\Core\Services\IndicateursAdministration;
use Modules\Core\Services\ServiceCompteUtilisateur;
use Modules\Core\Services\ServiceRechercheUtilisateur;
use Modules\Core\Services\ServiceUtilisateur;

/**
 * API-L1 tag Utilisateurs — GET/POST /utilisateurs, PATCH /utilisateurs/{id},
 * POST /utilisateurs/{id}/desactiver. EF-1.3, RG-23, CA-19, CA-20.
 */
class UtilisateurController extends ControllerAbstrait
{
    public function __construct(
        private readonly ServiceUtilisateur $serviceUtilisateur,
        private readonly ServiceRechercheUtilisateur $serviceRecherche,
        private readonly ServiceCompteUtilisateur $serviceCompte,
        private readonly DesactivationUtilisateur $serviceDesactivation,
        private readonly IndicateursAdministration $indicateurs,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Utilisateur::class);

        $page = $this->serviceRecherche->liste(
            $this->utilisateurCourant($request),
            $request->query('q'),
            $request->has('actif') ? $request->boolean('actif') : null,
            $request->integer('equipe_id') ?: null,
            $request->query('role'),
            $this->parPage($request),
        );

        $page->getCollection()->loadMissing(['filiale', 'equipe', 'roles']);

        return $this->paginee($page, UtilisateurResource::class, $request);
    }

    public function store(EcritureUtilisateurRequest $request): JsonResponse
    {
        $this->authorize('create', Utilisateur::class);

        $donnees = $request->safe()->except('roles');
        /** @var list<string> $roles */
        $roles = $request->validated('roles');

        $utilisateur = $this->traduireConflitUnicite(
            fn (): Utilisateur => $this->serviceCompte->creer($donnees, $roles, $this->utilisateurCourant($request)),
            'EF-1.3',
            'Cette adresse e-mail est deja utilisee.',
        );

        $utilisateur->loadMissing(['filiale', 'equipe', 'roles']);

        return (new UtilisateurResource($utilisateur))->response()->setStatusCode(201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $cible = $this->serviceUtilisateur->trouver($this->utilisateurCourant($request), $id);

        if ($cible === null) {
            abort(404);
        }

        $this->authorize('view', $cible);

        $cible->loadMissing(['filiale', 'equipe', 'roles']);

        return (new UtilisateurResource($cible))->response();
    }

    public function update(EcritureUtilisateurPartielleRequest $request, int $id): JsonResponse
    {
        $cible = $this->serviceUtilisateur->trouver($this->utilisateurCourant($request), $id);

        if ($cible === null) {
            abort(404);
        }

        $this->authorize('update', $cible);

        $donnees = $request->safe()->except('roles');
        /** @var list<string>|null $roles */
        $roles = $request->has('roles') ? $request->validated('roles') : null;

        $utilisateur = $this->traduireConflitUnicite(
            fn (): Utilisateur => $this->serviceCompte->modifier($cible, $donnees, $roles, $this->utilisateurCourant($request)),
            'EF-1.3',
            'Cette adresse e-mail est deja utilisee.',
        );

        $utilisateur->loadMissing(['filiale', 'equipe', 'roles']);

        return (new UtilisateurResource($utilisateur))->response();
    }

    public function desactiver(Request $request, int $id): JsonResponse
    {
        $cible = $this->serviceUtilisateur->trouver($this->utilisateurCourant($request), $id);

        if ($cible === null) {
            abort(404);
        }

        $this->authorize('desactiver', $cible);

        $resultat = $this->serviceDesactivation->desactiver($cible, $this->utilisateurCourant($request), $request->ip());

        if ($resultat->estBloquante()) {
            throw new ConflitDonnees('RG-23', 'Ce compte est encore porteur de pistes actives ou titulaire de comptes.');
        }

        return (new ResultatDesactivationResource([
            'utilisateur' => $cible->refresh()->load(['filiale', 'equipe', 'roles']),
            'resultat' => $resultat,
        ]))->response();
    }

    /**
     * POST /utilisateurs/{id}/reactiver — miroir de desactiver() ci-dessus,
     * ajoute le 2026-12-05 (decision utilisateur : jusqu'ici aucune route ne
     * permettait de reactiver un compte, pour aucun role). Memes garanties
     * de controleur mince : aucune verification RG-23 (desactiver() ne
     * s'applique qu'au sens aller), delegue integralement a
     * DesactivationUtilisateur::reactiver().
     */
    public function reactiver(Request $request, int $id): JsonResponse
    {
        $cible = $this->serviceUtilisateur->trouver($this->utilisateurCourant($request), $id);

        if ($cible === null) {
            abort(404);
        }

        $this->authorize('reactiver', $cible);

        $utilisateur = $this->serviceDesactivation->reactiver($cible, $this->utilisateurCourant($request), $request->ip());

        $utilisateur->loadMissing(['filiale', 'equipe', 'roles']);

        return (new UtilisateurResource($utilisateur))->response();
    }

    /**
     * API-L1 tag Utilisateurs — GET /utilisateurs/indicateurs-groupe.
     * Mission dev-backend (ecran admin_groupe /utilisateurs, 15/10/2026,
     * docs/decisions.md). RESERVE A admin_groupe
     * (UtilisateurPolicy::voirIndicateursGroupe) : pourcentage de double
     * authentification parmi les roles sensibles, commerciaux sans double
     * authentification, comptes actuellement verrouilles.
     */
    public function indicateursGroupe(): JsonResponse
    {
        $this->authorize('voirIndicateursGroupe', Utilisateur::class);

        return (new IndicateursGroupeUtilisateursResource($this->indicateurs->bandeauUtilisateurs()))->response();
    }
}
