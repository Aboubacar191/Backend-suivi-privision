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
use Modules\Core\Http\Resources\UtilisateurResumeResource;
use Modules\Core\Models\Tiers;
use Modules\Core\Policies\Concerns\RolesCumules;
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
            // Audit du 2026-12-03 (écran /filiale/comptes/assignation) —
            // décision utilisateur explicite : CE SEUL écran a besoin de
            // voir le total et l'affectation de TOUTE la filiale (pour
            // survoler/équilibrer entre équipes), alors que le Portefeuille
            // (écran /filiale/comptes) doit rester borné à SA SEULE équipe
            // (cf. filtre juste en dessous). Lecture SEULE : reaffecter()
            // reste équipe-borné (AffectationComptePolicy::reaffecter()),
            // ce paramètre n'élargit aucun droit d'écriture.
            'perimetre' => ['sometimes', 'string', 'in:equipe,filiale'],
            'q' => ['sometimes', 'string', 'max:120'],
            // API-L2 listerTiers — Secteur (activite) et Ville : filtres de
            // liste deroulante (egalite EXACTE), pas de recherche floue.
            // ILIKE n'a pas de sens ici : la valeur vient d'un menu peuple
            // par GET /tiers/valeurs-filtres, donc toujours une valeur
            // EXISTANTE et exacte ; une correspondance partielle melangerait
            // silencieusement des secteurs distincts (« Banque » et
            // « Banque assurance »). q reste le SEUL canal de recherche
            // textuelle libre.
            'activite' => ['sometimes', 'string', 'max:200'],
            'ville' => ['sometimes', 'string', 'max:100'],
        ]);

        $query = Tiers::query()->with('titulaire');

        // Audit du 2026-12-03 — TiersPolicy::view() restreint
        // responsable_commercial a Tiers::releveDeLequipe() (titulaire de
        // SA SEULE equipe), mais cette liste n'appliquait AUCUN filtre
        // equivalent : elle montrait des tiers d'autres equipes de la
        // meme filiale, dont le clic rendait un 403 masque en message
        // generique. dg_filiale/dirigeant_groupe/admin_groupe ne sont PAS
        // restreints (RolesCumules : un octroi plus large ailleurs
        // l'emporte, jamais un refus au nom d'un role deja porte).
        $utilisateurCourant = $this->utilisateurCourant($request);

        if (
            $request->query('perimetre') !== 'filiale'
            && RolesCumules::unRoleParmi($utilisateurCourant, ['responsable_commercial'])
            && ! RolesCumules::unRoleParmi($utilisateurCourant, ['dg_filiale', 'dirigeant_groupe', 'admin_groupe'])
        ) {
            $equipeId = $utilisateurCourant->equipe_id;

            // $equipeId === null : Eloquent traduirait where('equipe_id', null)
            // en whereNull (IS NULL), qui matcherait a tort tout titulaire SANS
            // equipe — l'inverse de Tiers::releveDeLequipe(null) (toujours
            // false). whereRaw('1 = 0') reproduit fidelement ce refus.
            $query->where(fn ($q) => $equipeId !== null
                ? $q->whereHas('titulaire', fn ($sous) => $sous->where('equipe_id', $equipeId))
                : $q->whereRaw('1 = 0'));
        }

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

        if (($activite = $request->query('activite')) !== null && $activite !== '') {
            // Egalite EXACTE : une valeur hors perimetre ne rend pas 403,
            // meme logique que titulaire_id ci-dessus — elle rend une page
            // vide (le Global Scope l'assure deja).
            $query->where('activite', $activite);
        }

        if (($ville = $request->query('ville')) !== null && $ville !== '') {
            $query->where('ville', $ville);
        }

        $page = $query->orderByDesc('id')->paginate($this->parPage($request));

        return $this->paginee($page, TiersResource::class, $request);
    }

    /**
     * API-L2 operationId=listerValeursFiltresTiers — EF-4.x, peuple les
     * menus deroulants « Secteur » (activite), « Ville » et « Titulaire » de
     * l'ecran de liste SANS ouvrir Modules\Core\Policies\UtilisateurPolicy
     * ::viewAny (qui exclut le role commercial, decision volontaire : un
     * commercial ne parcourt pas l'annuaire de ses collegues). MEME
     * autorisation (viewAny sur Tiers::class) et MEME Global Scope de
     * filiale que listerTiers : cette route ne rend donc JAMAIS plus que ce
     * que GET /tiers autorise deja a voir — un titulaire n'y apparait que
     * s'il est titulaire d'au moins un tiers du perimetre de l'appelant,
     * jamais l'annuaire complet de la filiale.
     *
     * Tiers ARCHIVES exclus, par coherence avec le comportement PAR DEFAUT
     * de listerTiers (?statut=archive n'est pas pertinent pour peupler un
     * filtre de l'ecran courant).
     *
     * ANTI-N+1 : trois requetes au total, une par liste — aucune boucle,
     * aucune requete par valeur. Le troisieme jeu (titulaires) est obtenu
     * par UNE JOINTURE sur core_utilisateur a partir du Builder Tiers deja
     * cloisonne, jamais via Utilisateur::query() (ADR-L1-04 : ce modele ne
     * porte aucun Global Scope propre et ouvrirait l'annuaire complet si on
     * l'interrogeait directement).
     */
    public function valeursFiltres(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Tiers::class);

        $perimetreVisible = static fn () => Tiers::query()->where('statut', '<>', 'archive');

        $villes = $perimetreVisible()
            ->whereNotNull('ville')
            ->distinct()
            ->orderBy('ville')
            ->pluck('ville')
            ->values();

        $activites = $perimetreVisible()
            ->whereNotNull('activite')
            ->distinct()
            ->orderBy('activite')
            ->pluck('activite')
            ->values();

        $titulaires = $perimetreVisible()
            ->whereNotNull('titulaire_id')
            ->join('core_utilisateur', 'core_utilisateur.id', '=', 'core_tiers.titulaire_id')
            ->distinct()
            ->orderBy('core_utilisateur.nom')
            ->toBase()
            ->get([
                'core_utilisateur.id as id',
                'core_utilisateur.nom as nom',
                'core_utilisateur.prenom as prenom',
            ]);

        return response()->json([
            'villes' => $villes,
            'activites' => $activites,
            'titulaires' => UtilisateurResumeResource::collection($titulaires),
        ]);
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
