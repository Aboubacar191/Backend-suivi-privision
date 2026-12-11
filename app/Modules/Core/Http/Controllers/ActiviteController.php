<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Requests\CorrectifActiviteRequest;
use Modules\Core\Http\Requests\EcritureActivitePartielleRequest;
use Modules\Core\Http\Requests\EcritureActiviteRequest;
use Modules\Core\Http\Resources\ActiviteResource;
use Modules\Core\Models\Activite;
use Modules\Core\Services\EnregistrementActivite;
use Modules\Core\Services\ServiceParticipantActivite;

/**
 * API-L2 tag Activites — GET/POST /activites, PATCH /activites/{id},
 * POST /activites/{id}/correctif. RG-10, RG-22, CA-34, CA-40. La date, le
 * delai et l'historisation vivent dans
 * Modules\Core\Services\EnregistrementActivite (appele, non reecrit) ; les
 * participants dans Modules\Core\Services\ServiceParticipantActivite
 * (NOUVEAU, mission L2c).
 */
class ActiviteController extends ControllerAbstrait
{
    private const RELATIONS = ['typeActivite', 'auteur', 'piste', 'tiers', 'participants.contact', 'participants.utilisateur'];

    public function __construct(
        private readonly EnregistrementActivite $enregistrement,
        private readonly ServiceParticipantActivite $participants,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Activite::class);

        $request->validate([
            'piste_id' => ['sometimes', 'integer', 'min:1'],
            'tiers_id' => ['sometimes', 'integer', 'min:1'],
            'type_id' => ['sometimes', 'integer', 'min:1'],
            'du' => ['sometimes', 'date'],
            'au' => ['sometimes', 'date', 'after_or_equal:du'],
        ]);

        // BUG DE SECURITE CORRIGE : Activite::visiblesPar() restreint
        // desormais la LISTE a la meme semantique que ActivitePolicy::view()
        // (appartientA()/releveDeLequipe()), au lieu du seul Global Scope de
        // filiale. Voir le docbloc de Activite::visiblesPar() pour le detail
        // de la fuite constatee et de la fermeture appliquee.
        $query = Activite::visiblesPar($this->utilisateurCourant($request))->with(self::RELATIONS);

        if (($pisteId = $request->integer('piste_id')) > 0) {
            $query->where('piste_id', $pisteId);
        }

        if (($tiersId = $request->integer('tiers_id')) > 0) {
            $query->where('tiers_id', $tiersId);
        }

        if (($typeId = $request->integer('type_id')) > 0) {
            $query->where('type_activite_id', $typeId);
        }

        if ($request->filled('du')) {
            $query->whereDate('date_heure', '>=', (string) $request->query('du'));
        }

        if ($request->filled('au')) {
            $query->whereDate('date_heure', '<=', (string) $request->query('au'));
        }

        $page = $query->orderByDesc('date_heure')->paginate($this->parPage($request));

        return $this->paginee($page, ActiviteResource::class, $request);
    }

    /**
     * Ajout du 2026-12-02 (audit activite-detail) — AUCUNE lecture unitaire
     * n'existait avant ce point : la fiche detail du front recuperait une
     * page de 100 activites (GET /activites?par_page=100) et cherchait la
     * sienne dedans, invisible au-dela. ActivitePolicy::view() existe
     * depuis L2 (deja citee par le docbloc de index() ci-dessus comme
     * reference de semantique de Activite::visiblesPar()) : aucune Policy
     * nouvelle, seule la route et cette methode manquaient.
     */
    public function show(int $id): JsonResponse
    {
        $activite = Activite::query()->with(self::RELATIONS)->findOrFail($id);

        $this->authorize('view', $activite);

        return (new ActiviteResource($activite))->response();
    }

    public function store(EcritureActiviteRequest $request): JsonResponse
    {
        $this->authorize('create', Activite::class);

        $auteur = $this->utilisateurCourant($request);
        $donnees = $request->safe()->except(['participants']);
        $listeParticipants = $request->validated('participants') ?? [];

        $activite = $this->enregistrement->enregistrer($donnees, (int) $auteur->filiale_id, $auteur);

        if ($listeParticipants !== []) {
            $this->participants->definir($activite, $listeParticipants, $auteur);
        }

        $activite->loadMissing(self::RELATIONS);

        return (new ActiviteResource($activite))->response()->setStatusCode(201);
    }

    /**
     * Audit du 2026-12-02 — PATCH /activites/{id} porte un AIGUILLAGE, meme
     * patron que ActionSuiviController::update() (API-L3) : statut='annulee'
     * ou 'realisee' routent vers EnregistrementActivite::annuler()/
     * realiser(), sinon modifier() comme avant. Ce n'est pas une regle de
     * gestion ecrite ici, un routage.
     */
    public function update(EcritureActivitePartielleRequest $request, int $id): JsonResponse
    {
        $activite = Activite::query()->findOrFail($id);

        $this->authorize('update', $activite);

        $auteur = $this->utilisateurCourant($request);
        $statutCible = $request->validated('statut');

        if ($statutCible === 'annulee') {
            $activite = $this->enregistrement->annuler($activite, (string) $request->validated('motif_annulation'), $auteur);
        } elseif ($statutCible === 'realisee') {
            $activite = $this->enregistrement->realiser($activite, $auteur);
        } else {
            $donnees = $request->safe()->except(['participants', 'statut', 'motif_annulation']);
            $activite = $this->enregistrement->modifier($activite, $donnees, $auteur);

            if ($request->has('participants')) {
                $this->participants->definir($activite, $request->validated('participants') ?? [], $auteur);
            }
        }

        $activite->loadMissing(self::RELATIONS);

        return (new ActiviteResource($activite))->response();
    }

    public function correctif(CorrectifActiviteRequest $request, int $id): JsonResponse
    {
        $originale = Activite::query()->findOrFail($id);

        $this->authorize('corriger', $originale);

        $auteur = $this->utilisateurCourant($request);
        $donnees = $request->safe()->except(['participants']);
        $listeParticipants = $request->validated('participants') ?? [];

        $correctif = $this->enregistrement->corriger($originale, $donnees, $auteur);

        if ($listeParticipants !== []) {
            $this->participants->definir($correctif, $listeParticipants, $auteur);
        }

        $correctif->loadMissing(self::RELATIONS);

        return (new ActiviteResource($correctif))->response()->setStatusCode(201);
    }
}
