<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Http\Requests\EcritureDevisRequest;
use Modules\Core\Http\Requests\EmissionDevisRequest;
use Modules\Core\Http\Requests\ReponseDevisRequest;
use Modules\Core\Http\Resources\DevisResource;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Piste;
use Modules\Core\Services\ReponseDevis;
use Modules\Core\Services\ServiceDevis;
use Modules\Core\Services\StockageBonAccord;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * API-L2 tag Devis — GET/POST /devis, GET /devis/{id},
 * POST /devis/{id}/emettre, POST /devis/{id}/reponse. RG-13, RG-16, RG-22,
 * CA-35, ADR-L2-05. EN-TETE SEUL : aucune lecture ni ecriture de
 * suivi_ligne_devis (CLAUDE.md § 1).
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
            'tiers_id' => ['sometimes', 'integer', 'min:1'],
            'porteur_id' => ['sometimes', 'integer', 'min:1'],
            'du' => ['sometimes', 'date'],
            'au' => ['sometimes', 'date', 'after_or_equal:du'],
        ]);

        // AJOUT DU 08/10/2026 (ecran Devis, liste globale, ecran 80) —
        // piste.tiers et piste.porteur sont eager-charges en GROUPE sur la
        // page entiere, jamais une requete par ligne : DevisResource lit
        // ensuite Devis.piste et Devis.commercial sur des relations deja en
        // memoire (anti-N+1, ARCHI-L3 ADR-L3-03).
        //
        // BUG DE SECURITE CORRIGE (meme classe que celui deja corrige sur
        // GET /activites) — Devis::query() seul ne filtrait QUE par
        // filiale_id (Global Scope FiltragePerimetreFiliale) : un commercial
        // recevait TOUS les devis de sa filiale, y compris ceux de pistes ou
        // il n'est ni porteur ni co-commercial. Devis::visiblesPar() ferme
        // cette fuite ; les filtres ci-dessous (statut, piste_id, tiers_id,
        // du, au) restent des RESTRICTIONS SUPPLEMENTAIRES (ET logique) sur
        // cet ensemble desormais borne, jamais un remplacement.
        $query = Devis::visiblesPar($this->utilisateurCourant($request))
            ->with(['contactDestinataire', 'piste.tiers', 'piste.porteur']);

        if (($statut = $request->query('statut')) !== null) {
            $query->where('statut', $statut);
        }

        if (($pisteId = $request->integer('piste_id')) > 0) {
            $query->where('piste_id', $pisteId);
        }

        // API-L2 (ajout du 07/10/2026, ecran 22 « Synthese » de la fiche
        // tiers) — UNION des devis de TOUTES les pistes du tiers,
        // INDEPENDANTE de piste_id (les deux sont combinables). Sous-requete
        // sur core_piste.tiers_id, jamais une requete par piste (anti-N+1) :
        // un tiers peut porter plusieurs pistes, donc plusieurs lots de
        // devis.
        if (($tiersId = $request->integer('tiers_id')) > 0) {
            $query->whereIn('piste_id', Piste::query()->where('tiers_id', $tiersId)->select('id'));
        }

        // Audit du 2026-12-03 (bascule Mode Commercial/Manager, ecran
        // Offres) — RESTRICTION SUPPLEMENTAIRE (ET logique) sur l'ensemble
        // deja borne par visiblesPar() : un responsable_commercial voit par
        // defaut TOUTE son equipe, ce filtre lui permet de ne voir QUE ses
        // propres devis (porteur de la piste), symetrique a
        // PisteController::index()::porteur_id.
        if (($porteurId = $request->integer('porteur_id')) > 0) {
            $query->whereIn('piste_id', Piste::query()->where('porteur_id', $porteurId)->select('id'));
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

        $devis->loadMissing(['contactDestinataire', 'piste.tiers', 'piste.porteur']);

        return (new DevisResource($devis))->response()->setStatusCode(201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $devis = Devis::query()->with(['contactDestinataire', 'piste.tiers', 'piste.porteur'])->findOrFail($id);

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
        $devis->loadMissing(['contactDestinataire', 'piste.tiers', 'piste.porteur']);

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

        $devis->loadMissing(['contactDestinataire', 'piste.tiers', 'piste.porteur']);

        return (new DevisResource($devis))->response();
    }

    /**
     * API-L2, extension x-livraison-bon-accord (hors de `paths` a dessein,
     * voir le contrat) — GET /api/v1/devis/{id}/bon-accord. Point de
     * livraison de l'URL signee rendue par Devis.bon_accord_url.
     *
     * ACCES : middleware 'auth:sanctum' PUIS 'signed', POSES SUR LA ROUTE
     * (routes/api.php) — CORRECTIF SEC-L4-01. Jusque-la seul 'signed'
     * protegeait cette route : Auth::user() valait alors null, ce qui
     * DESACTIVE le Global Scope Modules\Core\Models\Scopes\
     * FiltragePerimetreFiliale (RGL0-05) et laissait Devis::query()->find()
     * rendre n'importe quel devis de n'importe quelle filiale a quiconque
     * detenait l'URL. 'auth:sanctum' est desormais EXIGE EN PLUS de
     * 'signed', jamais a sa place : la signature reste necessaire, le jeton
     * ne fait que restaurer le Global Scope ci-dessous.
     *
     * LA POLICY EST DEJA VERIFIEE AU MOMENT DE LA GENERATION de l'URL, sous
     * Global Scope (DevisResource, appelee uniquement apres
     * $this->authorize(...) dans index/show/store/emettre/reponse
     * ci-dessus). CE QUE CETTE METHODE VERIFIE EN PLUS, MAINTENANT QUE
     * l'utilisateur est authentifie : le Global Scope de
     * FiltragePerimetreFiliale s'applique de nouveau a Devis::query()
     * ci-dessous, sur le perimetre COMMERCIAL de l'appelant COURANT — pas
     * necessairement celui qui a genere l'URL. Un devis hors de ce
     * perimetre rend find($id) === null, donc 404 (jamais 403 : un 403
     * confirmerait l'existence du devis a qui n'a pas le droit de le
     * savoir).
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

    /**
     * L4d-1 (fermeture de fuite, ET-09/ADR-L4-07) — API-L4.json, extension
     * x-livraison-pdf (rappelee au meme caractere pres par API-L2.json,
     * ARB-L4-01 EXECUTE) — GET /api/v1/devis/{id}/pdf. Point de livraison de
     * l'URL signee rendue par Devis.pdf_url / DevisResume.pdf_url.
     *
     * MEME PATRON EXACT QUE bonAccord() CI-DESSUS, ligne pour ligne :
     *
     * ACCES : middleware 'auth:sanctum' PUIS 'signed', POSES SUR LA ROUTE
     * (routes/api.php) — CORRECTIF SEC-L4-01, meme defaut et meme correctif
     * qu'a bonAccord() ci-dessus : seul 'signed' protegeait cette route,
     * Auth::user() valait null, le Global Scope etait desactive (RGL0-05) et
     * find($id) rendait n'importe quel devis a quiconque detenait l'URL.
     * Illuminate\Routing\Middleware\ValidateSignature rend deja 403 pour une
     * signature invalide ou expiree AVANT d'atteindre cette methode : DEUX
     * des quatre controles imposes par le contrat (signature valide, non
     * expiree) sont donc actes en arrivant ici.
     *
     * LES DEUX AUTRES — devis portant effectivement un pdf_path, ET devis
     * appartenant aux filiales autorisees (Global Scope) — SONT LES QUATRE,
     * PAS TROIS, imposes par x-livraison-pdf.controles. Le troisieme est
     * verifie ci-dessous (abort_if). Le quatrieme est desormais VERIFIE ICI,
     * A NOUVEAU, MAINTENANT QUE 'auth:sanctum' RESTAURE Auth::user() : le
     * Global Scope de FiltragePerimetreFiliale s'applique a Devis::query()
     * ci-dessous sur le perimetre COMMERCIAL de l'appelant COURANT — pas
     * necessairement celui qui a genere l'URL a l'origine. Un devis hors de
     * ce perimetre rend find($id) === null, donc 404 (jamais 403 : un 403
     * confirmerait l'existence du devis a qui n'a pas le droit de le
     * savoir).
     *
     * NE REND JAMAIS pdf_path : ni en-tete, ni corps d'erreur. Le nom du
     * fichier telecharge est RECONSTRUIT COTE SERVEUR a partir du numero du
     * devis (x-livraison-pdf.reponses), jamais a partir d'une donnee
     * d'entree.
     */
    public function pdf(Request $request, int $id): BinaryFileResponse
    {
        $devis = Devis::query()->find($id);

        abort_if($devis === null || $devis->pdf_path === null, 404);

        abort_unless(Storage::disk('local')->exists($devis->pdf_path), 404);

        $numero = $devis->numero ?? sprintf('devis-%d', $devis->getKey());
        $nomTelecharge = sprintf('%s.pdf', str_replace('/', '-', $numero));

        return response()->download(Storage::disk('local')->path($devis->pdf_path), $nomTelecharge);
    }
}
