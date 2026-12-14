<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Http\Requests\EcritureFilialePartielleRequest;
use Modules\Core\Http\Requests\EcritureFilialeRequest;
use Modules\Core\Http\Requests\EcritureLogoFilialeRequest;
use Modules\Core\Http\Requests\OnboardingFilialeRequest;
use Modules\Core\Http\Resources\FilialeResource;
use Modules\Core\Http\Resources\IndicateursGroupeFilialesResource;
use Modules\Core\Http\Resources\UtilisateurResource;
use Modules\Core\Models\Filiale;
use Modules\Core\Services\IndicateursAdministration;
use Modules\Core\Services\OnboardingFiliale;
use Modules\Core\Services\ServiceFiliale;
use Modules\Core\Services\StockageLogoFiliale;

/**
 * API-L1 tag Organisation — GET/POST /filiales, PATCH /filiales/{id}.
 * EF-1.1, US-12.
 */
class FilialeController extends ControllerAbstrait
{
    public function __construct(
        private readonly ServiceFiliale $service,
        private readonly IndicateursAdministration $indicateurs,
        private readonly StockageLogoFiliale $stockageLogo,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Filiale::class);

        $page = $this->service->liste(
            $this->utilisateurCourant($request),
            $request->query('q'),
            $request->has('actif') ? $request->boolean('actif') : null,
            $this->parPage($request),
        );

        // ADDENDUM (mission dev-backend, ecran admin_groupe
        // /filiales-groupe, 15/10/2026, docs/decisions.md) —
        // ?avec_statistiques_administration=1, RESERVE A admin_groupe
        // (FilialePolicy::voirIndicateursGroupe) : un appelant NON autorise
        // qui pose ce parametre est IGNORE SILENCIEUSEMENT (statistiques
        // null), jamais un 403 sur cette route ouverte aux cinq roles — le
        // parametre ne retrecit jamais la liste elle-meme, il ne fait
        // qu'ajouter une projection optionnelle.
        if ($request->boolean('avec_statistiques_administration')
            && $this->utilisateurCourant($request)->can('voirIndicateursGroupe', Filiale::class)) {
            $filialeIds = $page->getCollection()->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $statistiques = $this->indicateurs->statistiquesParFiliale($filialeIds);

            $page->getCollection()->each(function (Filiale $filiale) use ($statistiques): void {
                $filiale->statistiquesAdministration = $statistiques[$filiale->getKey()] ?? null;
            });
        }

        return $this->paginee($page, FilialeResource::class, $request);
    }

    /**
     * API-L1 tag Organisation — GET /filiales/indicateurs-groupe. Mission
     * dev-backend (ecran admin_groupe /filiales-groupe, 15/10/2026,
     * docs/decisions.md). RESERVE A admin_groupe
     * (FilialePolicy::voirIndicateursGroupe) : connexions/echecs de
     * connexion des 30 derniers jours et comptes actuellement verrouilles,
     * sur TOUT LE GROUPE.
     */
    public function indicateursGroupe(): JsonResponse
    {
        $this->authorize('voirIndicateursGroupe', Filiale::class);

        return (new IndicateursGroupeFilialesResource($this->indicateurs->bandeauGroupe()))->response();
    }

    public function store(EcritureFilialeRequest $request): JsonResponse
    {
        $this->authorize('create', Filiale::class);

        $filiale = $this->service->creer($request->validated(), $this->utilisateurCourant($request));

        return (new FilialeResource($filiale))->response()->setStatusCode(201);
    }

    /**
     * Decision LLM Council D4 (16/11/2026) — POST /filiales/onboarding.
     * Creation atomique de la filiale, de ses parametres, de ses modules
     * actifs et de son premier dirigeant (dg_filiale), reservee a
     * admin_groupe (FilialePolicy::create).
     */
    public function onboarding(OnboardingFilialeRequest $request, OnboardingFiliale $onboarding): JsonResponse
    {
        $this->authorize('create', Filiale::class);

        $donnees = $request->validated();
        $resultat = $onboarding->onboarder(
            $donnees['filiale'],
            $donnees['modules'],
            $donnees['dirigeant'],
            $this->utilisateurCourant($request),
            $request->ip(),
        );

        return response()->json([
            'filiale' => (new FilialeResource($resultat['filiale']))->resolve($request),
            'modules' => $resultat['modules'],
            'dirigeant' => (new UtilisateurResource($resultat['dirigeant']))->resolve($request),
        ], 201);
    }

    public function update(EcritureFilialePartielleRequest $request, int $id): JsonResponse
    {
        $filiale = Filiale::query()->findOrFail($id);

        $this->authorize('update', $filiale);

        $filiale = $this->service->modifier($filiale, $request->validated(), $this->utilisateurCourant($request));

        return (new FilialeResource($filiale))->response();
    }

    /**
     * API-L1 POST /filiales/{id}/logo — decision utilisateur directe du
     * 22/10/2026 (docs/decisions.md). Autorisation : FilialePolicy::update
     * REUTILISEE DIRECTEMENT (admin_groupe seul, meme gate que la
     * modification des autres attributs structurels de la filiale) —
     * AUCUNE NOUVELLE METHODE DE POLICY.
     *
     * MEME PATRON EXACT QUE Modules\Suivi\Http\Controllers\
     * ModeleDevisController::televerserLogo() : ECRITURE DU NOUVEAU FICHIER
     * D'ABORD (stocker() leve si l'ecriture echoue, auquel cas l'ancien logo
     * n'est jamais touche), SUPPRESSION DE L'ANCIEN FICHIER APRES
     * CONFIRMATION DE L'ECRITURE DU NOUVEAU, JAMAIS AVANT.
     */
    public function televerserLogo(EcritureLogoFilialeRequest $request, int $id): JsonResponse
    {
        $filiale = Filiale::query()->findOrFail($id);

        $this->authorize('update', $filiale);

        $ancienChemin = $filiale->logo_path;

        $nouveauChemin = $this->stockageLogo->stocker($request->file('logo'), $filiale->getKey());

        if ($ancienChemin !== null) {
            $this->stockageLogo->supprimer($ancienChemin);
        }

        $filiale->logo_path = $nouveauChemin;
        $filiale->save();

        return (new FilialeResource($filiale))->response();
    }

    /**
     * Point de livraison signe, route nommee 'filiales.logo' — SERT LE
     * FICHIER via Storage::disk('local')->response(), jamais un lien direct
     * (disque prive, hors webroot). MIDDLEWARE 'auth:sanctum' PUIS 'signed'
     * (routes/api.php) : une signature invalide ou expiree est rejetee par
     * Illuminate\Routing\Middleware\ValidateSignature AVANT MEME D'ATTEINDRE
     * cette methode ; sur le CHEMIN NOMINAL (signature valide),
     * FilialePolicy::view s'applique quand meme explicitement ci-dessous —
     * meme discipline que Modules\Suivi\Http\Controllers\
     * ModeleDevisController::livrerLogo() (SEC-L4-01).
     *
     * 404 si filiale ou logo introuvable, JAMAIS 403 pour ces deux cas :
     * un 403 confirmerait l'existence d'une ressource a quelqu'un qui n'a
     * pas le droit de savoir qu'elle existe (meme doctrine que devis.pdf/
     * devis.bon-accord). 403 reste le code d'un refus d'autorisation
     * applicative (FilialePolicy::view) sur une filiale qui existe bel et
     * bien, a la difference des deux cas d'introuvable ci-dessus.
     *
     * Incident deploiement 2026-12-14 (meme constat que GroupeController::
     * livrerLogo()) : Storage::response() (StreamedResponse, chunked)
     * traversait un octet parasite ajoute par un intermediaire du mutualise,
     * corrompant la signature PNG cote navigateur. Contenu charge en memoire
     * et renvoye par une Response classique (Content-Length explicite, non
     * chunked) : insensible a ce type d'alteration de flux.
     */
    public function livrerLogo(int $id): Response
    {
        $filiale = Filiale::query()->find($id);

        abort_if($filiale === null, 404);

        $this->authorize('view', $filiale);

        abort_if($filiale->logo_path === null, 404);

        abort_unless($this->stockageLogo->existe($filiale->logo_path), 404);

        $disque = Storage::disk($this->stockageLogo->nomDisque());

        return response($disque->get($filiale->logo_path), 200, [
            'Content-Type' => $disque->mimeType($filiale->logo_path) ?: 'application/octet-stream',
        ]);
    }
}
