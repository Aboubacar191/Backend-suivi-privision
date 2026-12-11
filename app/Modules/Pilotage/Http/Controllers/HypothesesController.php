<?php

namespace Modules\Pilotage\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Pilotage\Http\Controllers\Concerns\ResoutJeuHypotheses;
use Modules\Pilotage\Http\Requests\CreerJeuHypothesesRequest;
use Modules\Pilotage\Http\Requests\ModifierJeuHypothesesRequest;
use Modules\Pilotage\Http\Requests\ReviserJeuHypothesesRequest;
use Modules\Pilotage\Http\Requests\SoumettreJeuHypothesesRequest;
use Modules\Pilotage\Http\Requests\ValiderJeuHypothesesRequest;
use Modules\Pilotage\Http\Resources\JeuHypothesesResource;
use Modules\Pilotage\Http\Resources\ValeursObserveesResource;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\SuiviPeriode;
use Modules\Pilotage\Services\AgregatJeuHypotheses;
use Modules\Pilotage\Services\CalculCascade;
use Modules\Pilotage\Services\CycleVieJeuHypotheses;
use Modules\Pilotage\Services\RevisionJeuHypotheses;
use Modules\Pilotage\Services\ValeursObservees;

/**
 * API-L6 tag « Hypotheses » — GET/POST /pilotage/hypotheses,
 * PATCH /pilotage/hypotheses/{id} (ECART-L6-01 ferme le 25/10/2026),
 * POST /pilotage/hypotheses/{id}/soumettre, POST /pilotage/hypotheses/{id}/valider,
 * POST /pilotage/hypotheses/{id}/reviser (ECART-L6-02 ferme le 26/10/2026),
 * GET /pilotage/hypotheses/{id}/observe (EF-P6.1 a EF-P6.9, RG-P14, RG-P19,
 * RG-P20, ADR-L6-04, ADR-L6-05, ADR-L6-09).
 *
 * CONTROLEUR MINCE (FIX-L6-08) : valide l'entree via sa FormRequest,
 * autorise via la Policy, delegue TOUJOURS a un Service, rend une Resource.
 * Les trois ecarts d'emplacement autrefois portes ici sont resorbes : (1)
 * l'enchainement creation -> cascade vit desormais dans
 * Pilotage\Services\AgregatJeuHypotheses::creer() (ARB-L6-06), ce qui rend
 * l'invariant « tout jeu a une cascade » vrai quel que soit l'appelant, pas
 * seulement HTTP ; (2) 'periode_trop_longue' (ARB-L6-04) est produit par
 * AgregatJeuHypotheses::creer(), 'periode_chevauchante' (ARB-L6-02,
 * ARB-L6-03) par Pilotage\Services\CycleVieJeuHypotheses::valider() ; (3)
 * la resolution « jeu actif couvrant aujourd'hui » (ARB-L6-10) vit dans
 * CycleVieJeuHypotheses::jeuActifCouvrant().
 */
class HypothesesController extends ControllerAbstrait
{
    use ResoutJeuHypotheses;

    public function __construct(
        private readonly AgregatJeuHypotheses $agregat,
        private readonly CycleVieJeuHypotheses $cycleVie,
        private readonly RevisionJeuHypotheses $revision,
        private readonly ValeursObservees $valeursObservees,
        private readonly ResolveurParametreFiliale $parametres,
    ) {}

    /** @var list<string> */
    private const TRIS_VALIDES = ['date_debut', 'libelle', 'objectif_ca', 'statut', 'created_at'];

    /**
     * docs/api.md ligne 131 — GET /pilotage/hypotheses ?periode&statut.
     * AUCUN appel a authorize() : JeuHypothesesPolicy ne porte pas de
     * methode viewAny (ADR-L6-09, CINQ methodes seulement) — la visibilite
     * est entierement portee par le Global Scope (perimetreCommercial) et
     * par le scope de visibilite « les siens » pour un commercial pur. Un
     * admin_groupe recoit 200, data = [], jamais 403 (perimetre commercial
     * vide par construction).
     */
    public function index(Request $request): JsonResponse
    {
        $donnees = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'par_page' => ['sometimes', 'integer', 'min:1'],
            'periode' => ['sometimes', 'date_format:Y-m-d'],
            'statut' => ['sometimes', 'string', 'in:brouillon,en_validation,actif,archive'],
            'detail' => ['sometimes', 'string', 'in:entete,complet'],
            'tri' => ['sometimes', 'string', 'in:'.implode(',', self::TRIS_VALIDES)],
            'sens' => ['sometimes', 'string', 'in:asc,desc'],
        ]);

        $avecDetail = ($donnees['detail'] ?? 'entete') === 'complet';
        $utilisateur = $this->utilisateurCourant($request);

        $requete = JeuHypotheses::query()->with('valideur');

        if ($avecDetail) {
            $requete->with(['lignes.ligneOffre', 'repartitionMensuelle', 'repartitionCommercial.utilisateur']);
        }

        // CAS CONTRE-INTUITIF (ADR-L6-09 consequence 5) : « les siens » se
        // lit « les jeux ou j'ai une part » — un commercial PUR (aucun autre
        // role plus large) ne voit que les jeux ou repartition_commercial
        // porte son utilisateur_id. Le cumul avec un role plus large
        // (responsable_commercial, dg_filiale, dirigeant_groupe) NE RETIRE
        // JAMAIS un acces (lecon BUG-L1-14) : cette restriction ne
        // s'applique donc que lorsqu'aucun de ces roles plus larges n'est
        // porte.
        if (! $utilisateur->hasAnyRole(['responsable_commercial', 'dg_filiale', 'dirigeant_groupe']) && $utilisateur->hasRole('commercial')) {
            $requete->whereExists(function ($sous) use ($utilisateur): void {
                $sous->selectRaw('1')
                    ->from('pilotage_repartition_commercial')
                    ->whereColumn('pilotage_repartition_commercial.jeu_id', 'pilotage_jeu_hypotheses.id')
                    ->where('pilotage_repartition_commercial.utilisateur_id', $utilisateur->getKey());
            });
        }

        if (isset($donnees['periode'])) {
            $requete->where('date_debut', '<=', $donnees['periode'])->where('date_fin', '>=', $donnees['periode']);
        }

        if (isset($donnees['statut'])) {
            $requete->where('statut', $donnees['statut']);
        }

        $requete->orderBy($donnees['tri'] ?? 'date_debut', $donnees['sens'] ?? 'desc');

        $page = $requete->paginate($this->parPage($request));

        return response()->json([
            'data' => $page->getCollection()->map(fn (JeuHypotheses $jeu) => (new JeuHypothesesResource($jeu, $avecDetail))->toArray($request))->all(),
            'meta' => [
                'page' => $page->currentPage(),
                'par_page' => $page->perPage(),
                'total' => $page->total(),
                'total_pages' => $page->lastPage(),
            ],
        ]);
    }

    /**
     * docs/api.md lignes 132-136 — POST /pilotage/hypotheses. ADR-L6-04 :
     * agregat ecrit d'un seul bloc, dans une transaction, par
     * AgregatJeuHypotheses::creer(). La reponse rend TOUJOURS l'agregat
     * COMPLET (lignes, mensuel, commerciaux).
     */
    public function store(CreerJeuHypothesesRequest $request): JsonResponse
    {
        $this->authorize('create', JeuHypotheses::class);

        $utilisateur = $this->utilisateurCourant($request);
        $donnees = $request->validated();

        $entete = [
            'filiale_id' => $utilisateur->filiale_id,
            'libelle' => $donnees['libelle'],
            'date_debut' => $donnees['date_debut'],
            'date_fin' => $donnees['date_fin'],
            'objectif_ca' => $donnees['objectif_ca'],
            'taux_closing' => $donnees['taux_closing'],
            'taux_piste_offre' => $donnees['taux_piste_offre'],
            'rdv_moyens_par_offre' => $donnees['rdv_moyens_par_offre'],
            'created_by' => $utilisateur->getKey(),
            'updated_by' => $utilisateur->getKey(),
        ];

        if (isset($donnees['scenario'])) {
            $entete['scenario'] = $donnees['scenario'];
        }

        $jeu = $this->agregat->creer($entete, $donnees['lignes'], $donnees['mensuel'], $donnees['commerciaux'] ?? []);

        $jeu = $jeu->fresh(['lignes.ligneOffre', 'repartitionMensuelle', 'repartitionCommercial.utilisateur', 'valideur']);

        return (new JeuHypothesesResource($jeu, avecDetail: true))->response()->setStatusCode(201);
    }

    /**
     * docs/api.md ligne 134 — POST /pilotage/hypotheses/{id}/soumettre
     * (EF-P6.5). L'en-tete SEUL est rendu : lignes/mensuel/commerciaux
     * n'ont pas change.
     */
    public function soumettre(SoumettreJeuHypothesesRequest $request, int $id): JsonResponse
    {
        $jeu = $this->resoudreJeuAvecId($id);

        $this->authorize('soumettre', $jeu);

        $jeu = $this->cycleVie->soumettre($jeu);

        return (new JeuHypothesesResource($jeu))->response();
    }

    /**
     * docs/api.md ligne 135 — POST /pilotage/hypotheses/{id}/valider,
     * DG uniquement (RG-P14). decision = 'approuve' -> 'actif' ;
     * decision = 'rejete' -> 'brouillon', SUCCES en 200. L'en-tete SEUL est
     * rendu. 'commentaire' (AMB-L6-02 resolue le 25/10/2026) est transmis
     * tel quel au service, qui seul decide ou l'ecrire.
     */
    public function valider(ValiderJeuHypothesesRequest $request, int $id): JsonResponse
    {
        $jeu = $this->resoudreJeuAvecId($id);

        $this->authorize('valider', $jeu);

        $decision = $request->validated('decision');
        $commentaire = $request->validated('commentaire');

        $jeu = $this->cycleVie->valider($jeu, $this->utilisateurCourant($request), $decision, $commentaire);

        return (new JeuHypothesesResource($jeu))->response();
    }

    /**
     * PATCH /pilotage/hypotheses/{id} — ferme ECART-L6-01 (decision
     * utilisateur du 25/10/2026) : modifie un jeu en 'brouillon' D'UN SEUL
     * BLOC, meme agregat complet que store(). Reservee a
     * 'responsable_commercial' sur SA filiale (JeuHypothesesPolicy::update(),
     * deja ecrite, jamais atteinte avant cette route). Delegue a
     * Pilotage\Services\AgregatJeuHypotheses::modifier(), deja ecrit lui
     * aussi (ADR-L6-04) : cette route ne fait que le relier au monde HTTP.
     */
    public function modifier(ModifierJeuHypothesesRequest $request, int $id): JsonResponse
    {
        $jeu = $this->resoudreJeuAvecId($id);

        $this->authorize('update', $jeu);

        $donnees = $request->validated();

        $entete = [
            'libelle' => $donnees['libelle'],
            'date_debut' => $donnees['date_debut'],
            'date_fin' => $donnees['date_fin'],
            'objectif_ca' => $donnees['objectif_ca'],
            'taux_closing' => $donnees['taux_closing'],
            'taux_piste_offre' => $donnees['taux_piste_offre'],
            'rdv_moyens_par_offre' => $donnees['rdv_moyens_par_offre'],
            'updated_by' => $this->utilisateurCourant($request)->getKey(),
        ];

        if (isset($donnees['scenario'])) {
            $entete['scenario'] = $donnees['scenario'];
        }

        $jeu = $this->agregat->modifier($jeu, $entete, $donnees['lignes'], $donnees['mensuel'], $donnees['commerciaux'] ?? []);

        $jeu = $jeu->fresh(['lignes.ligneOffre', 'repartitionMensuelle', 'repartitionCommercial.utilisateur', 'valideur']);

        return (new JeuHypothesesResource($jeu, avecDetail: true))->response();
    }

    /**
     * POST /pilotage/hypotheses/{id}/reviser — ferme ECART-L6-02 (decision
     * utilisateur du 26/10/2026) : Pilotage\Services\RevisionJeuHypotheses::
     * reviser() (EF-P6.6) existait deja, teste, mais jamais relie a une
     * route HTTP. Reservee a 'responsable_commercial' : 'create' est
     * reutilisee EN FORME CLASSE (meme geste que simulerCascade, ARB-L6-07/
     * AMB-L6-07), une revision etant la creation d'un NOUVEAU jeu — ADR-L6-09
     * interdit une sixieme methode de Policy, et 'view' sur le jeu SOURCE
     * (deja verifiee par resoudreJeuAvecId() sous Global Scope) couvre le
     * perimetre de filiale. Le service refuse un jeu source non 'actif' en
     * 409 'jeu_non_actif'. La reponse rend l'AGREGAT COMPLET du nouveau
     * brouillon, meme convention que store()/modifier().
     */
    public function reviser(ReviserJeuHypothesesRequest $request, int $id): JsonResponse
    {
        $jeuSource = $this->resoudreJeuAvecId($id);

        $this->authorize('create', JeuHypotheses::class);

        $revision = $this->revision->reviser($jeuSource, $request->validated('libelle'));

        $revision = $revision->fresh(['lignes.ligneOffre', 'repartitionMensuelle', 'repartitionCommercial.utilisateur', 'valideur']);

        return (new JeuHypothesesResource($revision, avecDetail: true))->response()->setStatusCode(201);
    }

    /**
     * docs/api.md ligne 136 — GET /pilotage/hypotheses/{id}/observe
     * (EF-P6.8, RG-P19). NON PAGINEE : quatre valeurs, borne par
     * construction. 200 meme si aucun mois n'a d'instantane (mois_observes
     * = 0, les quatre valeurs a source = 'indisponible').
     */
    public function observer(Request $request, int $id): JsonResponse
    {
        $jeu = $this->resoudreJeuAvecId($id);

        $this->authorize('view', $jeu);

        $valeurs = $this->valeursObservees->pourJeu($jeu);
        $moisObserves = SuiviPeriode::query()->where('jeu_id', $jeu->getKey())->count();
        $seuilE4 = CalculCascade::convertirPourcentageEnDixMilliemes(
            $this->parametres->seuilEcartHypothesePct($jeu->filiale_id)
        );
        $seuilTexte = sprintf('%d.%04d', intdiv($seuilE4, 10000), $seuilE4 % 10000);

        return (new ValeursObserveesResource([
            'jeu' => $jeu,
            'moisObserves' => $moisObserves,
            'seuilEcart' => $seuilTexte,
            'valeurs' => $valeurs,
        ]))->response();
    }
}
