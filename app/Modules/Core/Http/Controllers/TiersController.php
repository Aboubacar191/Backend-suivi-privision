<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Http\Requests\ArchivageTiersRequest;
use Modules\Core\Http\Requests\DemandeConversionRequest;
use Modules\Core\Http\Requests\EcritureTiersPartielleRequest;
use Modules\Core\Http\Requests\EcritureTiersRequest;
use Modules\Core\Http\Resources\DoublonCandidatResource;
use Modules\Core\Http\Resources\ResultatConversionResource;
use Modules\Core\Http\Resources\TiersDetailleResource;
use Modules\Core\Http\Resources\TiersResource;
use Modules\Core\Models\Tiers;
use Modules\Core\Services\ConversionTiers;
use Modules\Core\Services\CreationTiers;
use Modules\Core\Services\DetectionDoublonTiers;
use Modules\Core\Services\ServiceTiers;
use Modules\Core\Services\TransitionStatutTiers;

/**
 * API-L2 tag Tiers — GET/POST /tiers, GET/PATCH /tiers/{id},
 * POST /tiers/{id}/archiver, POST /tiers/{id}/convertir,
 * POST /tiers/{id}/conversion/valider. RG-21, RG-25, CA-31, CA-32, CA-36,
 * CA-37. Contrôleur mince : valide (FormRequest), delegue (Service), rend
 * une Resource (CLAUDE.md § 2). Le cloisonnement de la liste (CA-41) n'est
 * PAS reecrit ici : Modules\Core\Models\Tiers porte le Global Scope
 * Modules\Core\Models\Scopes\FiltragePerimetreFiliale, applique
 * automatiquement a chaque Tiers::query().
 */
class TiersController extends ControllerAbstrait
{
    public function __construct(
        private readonly CreationTiers $creation,
        private readonly ServiceTiers $service,
        private readonly DetectionDoublonTiers $detection,
        private readonly TransitionStatutTiers $transitions,
        private readonly ConversionTiers $conversion,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Tiers::class);

        $request->validate([
            'statut' => ['sometimes', 'string', 'in:prospect,client,ancien_client,archive'],
            'titulaire_id' => ['sometimes', 'integer', 'min:1'],
            'q' => ['sometimes', 'string', 'max:120'],
        ]);

        $query = Tiers::query()->with('titulaire');

        $statut = $request->query('statut');

        if ($statut !== null) {
            $query->where('statut', $statut);
        } else {
            // API-L2 listerTiers : « par defaut les tiers archives sont
            // EXCLUS ; ?statut=archive les demande explicitement. »
            $query->where('statut', '<>', 'archive');
        }

        if (($titulaireId = $request->integer('titulaire_id')) > 0) {
            // API-L2 : une valeur hors perimetre ne rend pas 403 — elle rend
            // une page vide, le Global Scope l'assure deja sans code
            // supplementaire.
            $query->where('titulaire_id', $titulaireId);
        }

        if (($q = $request->query('q')) !== null && $q !== '') {
            $query->whereRaw('lower(raison_sociale) like ?', ['%'.mb_strtolower((string) $q).'%']);
        }

        $page = $query->orderByDesc('id')->paginate($this->parPage($request));

        return $this->paginee($page, TiersResource::class, $request);
    }

    public function store(EcritureTiersRequest $request): JsonResponse
    {
        $this->authorize('create', Tiers::class);

        $donnees = $request->safe()->except(['confirmer_doublon']);
        $confirmerDoublon = $request->boolean('confirmer_doublon');
        $filialeId = (int) $this->utilisateurCourant($request)->filiale_id;

        try {
            $tiers = $this->creation->creer($donnees, $filialeId, $confirmerDoublon, $this->utilisateurCourant($request));
        } catch (ConflitDonnees $exception) {
            return $this->reponseConflitDoublon(
                $exception,
                $filialeId,
                DetectionDoublonTiers::normaliser((string) $donnees['raison_sociale']),
                $donnees['rccm'] ?? null,
            );
        }

        // Modules\Core\Services\CreationTiers::creer() ne relit pas les
        // DEFAULT poses cote PostgreSQL (statut='prospect', complete_pct=0) :
        // meme cause que BUG-L1-03 (ServiceFiliale::creer, ServiceEquipe::creer,
        // mission S4c), constatee ici sur un service L2 different et non
        // reecrit (« tu les appelles ») — le refresh() est donc fait ICI,
        // au point d'appel, plutot que dans le service livre.
        return (new TiersResource($tiers->refresh()))->response()->setStatusCode(201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $tiers = Tiers::query()->with('titulaire')->findOrFail($id);

        $this->authorize('view', $tiers);

        $tiers->load(['historiqueStatuts' => fn ($requete) => $requete->with('valideur')->orderByDesc('date')]);
        $tiers->loadCount(['contacts as nb_contacts_actifs' => fn ($requete) => $requete->where('actif', true)]);

        return (new TiersDetailleResource($tiers))->response();
    }

    public function update(EcritureTiersPartielleRequest $request, int $id): JsonResponse
    {
        $tiers = Tiers::query()->findOrFail($id);

        $this->authorize('update', $tiers);

        try {
            $tiers = $this->service->modifier($tiers, $request->validated(), $this->utilisateurCourant($request));
        } catch (ConflitDonnees $exception) {
            $nouvelleRaisonSociale = $request->filled('raison_sociale')
                ? DetectionDoublonTiers::normaliser($request->string('raison_sociale')->toString())
                : $tiers->raison_sociale;

            return $this->reponseConflitDoublon($exception, $tiers->filiale_id, $nouvelleRaisonSociale, null);
        }

        return (new TiersResource($tiers))->response();
    }

    public function archiver(ArchivageTiersRequest $request, int $id): JsonResponse
    {
        $tiers = Tiers::query()->findOrFail($id);

        $this->authorize('archiver', $tiers);

        $this->transitions->archiver($tiers, $request->validated('motif'), $this->utilisateurCourant($request));

        return response()->json(null, 204);
    }

    public function convertir(DemandeConversionRequest $request, int $id): JsonResponse
    {
        $tiers = Tiers::query()->findOrFail($id);

        $this->authorize('convertir', $tiers);

        $donnees = $request->safe()->only([
            'rccm', 'compte_contribuable', 'adresse_facturation', 'contact_facturation_id', 'conditions_paiement',
        ]);

        $demande = $this->conversion->demander(
            $tiers,
            $donnees,
            $this->utilisateurCourant($request),
            $request->integer('piste_id') ?: null,
            $request->integer('devis_id') ?: null,
        );

        return (new ResultatConversionResource([
            'tiers' => $tiers->refresh(),
            'conversion_en_attente' => $demande->valide_par === null,
            'demande' => $demande,
        ]))->response();
    }

    public function validerConversion(Request $request, int $id): JsonResponse
    {
        $tiers = Tiers::query()->findOrFail($id);

        $this->authorize('validerConversion', $tiers);

        $demande = $this->conversion->valider($tiers, $this->utilisateurCourant($request));

        return (new ResultatConversionResource([
            'tiers' => $tiers->refresh(),
            'conversion_en_attente' => false,
            'demande' => $demande,
        ]))->response();
    }

    /**
     * API-L2 components.schemas.ConflitDoublonTiers, RG-21 — le corps du
     * 409 PORTE le ou les doublons : rejoue
     * Modules\Core\Services\DetectionDoublonTiers::detecter() (lecture pure,
     * service livre non reecrit) pour les assembler, la decision de refuser
     * ayant deja ete prise par Modules\Core\Services\CreationTiers ou
     * Modules\Core\Services\ServiceTiers.
     */
    private function reponseConflitDoublon(ConflitDonnees $exception, int $filialeId, string $raisonSociale, ?string $rccm): JsonResponse
    {
        $doublons = $this->detection->detecter($filialeId, $raisonSociale, $rccm);

        return response()->json([
            'message' => $exception->getMessage(),
            'code' => $exception->codeMetier,
            'doublons' => DoublonCandidatResource::collection($doublons),
            'confirmable' => $exception->codeMetier === 'doublon_rccm_probable',
        ], 409);
    }
}
