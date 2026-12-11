<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Rules\BooleenRequete;
use Modules\Suivi\Http\Requests\EcritureActionPartielleRequest;
use Modules\Suivi\Http\Requests\EcritureActionRequest;
use Modules\Suivi\Http\Requests\RealisationActionRequest;
use Modules\Suivi\Http\Resources\ActionResource;
use Modules\Suivi\Models\ActionSuivi as ActionSuiviModele;
use Modules\Suivi\Services\ActionSuivi as ActionSuiviService;

/**
 * API-L3 tag Actions — GET/POST /suivi/actions, PATCH /suivi/actions/{id},
 * POST /suivi/actions/{id}/realiser. EF-5.7, RG-11, RG-12, RG-22.
 * Controleur MINCE : delegue integralement a Modules\Suivi\Services\
 * ActionSuivi (deja livre — creer/reporter/realiser/annuler/modifier,
 * jamais reecrit) et a ActionSuiviPolicy (deja livree).
 *
 * PATCH /suivi/actions/{id} porte une CARTE D'AIGUILLAGE IMPOSEE par
 * API-L3, dans cet ordre : (1) echeance presente -> reporter() ; (2) statut
 * = 'annulee' -> annuler() ; (3) sinon -> modifier(). Ce n'est PAS une
 * regle de gestion ecrite ici : c'est un ROUTAGE vers trois methodes de
 * service qui, elles, portent chacune leurs propres regles
 * (garantirNonTerminale, incrementation de nb_reports...).
 */
class ActionSuiviController extends ControllerAbstrait
{
    /** @var list<string> */
    private const RELATIONS = ['piste.tiers', 'responsable', 'assignePar'];

    public function __construct(private readonly ActionSuiviService $service) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', ActionSuiviModele::class);

        $request->validate([
            'responsable_id' => ['sometimes', 'integer', 'min:1'],
            'statut' => ['sometimes', 'string', 'in:a_faire,en_cours,realisee,annulee'],
            'en_retard' => ['sometimes', new BooleenRequete],
            'piste_id' => ['sometimes', 'integer', 'min:1'],
            'affectation_id' => ['sometimes', 'integer', 'min:1'],
            // Ajout du 2026-12-02 (audit activite-detail) — aucun filtre ne
            // permettait de retrouver les actions liees a une activite
            // precise, alors que le lien existe bel et bien en base
            // (activite_origine_id / activite_realisation_id,
            // suivi_action_suivi). UN SEUL parametre, qui matche les DEUX
            // colonnes (OR) : du point de vue de la fiche activite, peu
            // importe que l'action l'ait declenchee ou qu'elle en garde la
            // trace de realisation, les deux sont « liees a cette
            // activite ».
            'activite_id' => ['sometimes', 'integer', 'min:1'],
            'du' => ['sometimes', 'date_format:Y-m-d'],
            'au' => ['sometimes', 'date_format:Y-m-d'],
        ]);

        $this->garantirBornesCoherentes($request);

        $requete = ActionSuiviModele::visiblesPar($this->utilisateurCourant($request))
            ->with(self::RELATIONS);

        $this->appliquerFiltres($requete, $request);

        $page = $requete->orderBy('echeance')->paginate($this->parPage($request));

        return $this->paginee($page, ActionResource::class, $request);
    }

    public function store(EcritureActionRequest $request): JsonResponse
    {
        $this->authorize('create', ActionSuiviModele::class);

        $auteur = $this->utilisateurCourant($request);

        // API-L3 EcritureAction.assigne_par : « Defaut : l'auteur de la
        // requete. » Le service livre (Modules\Suivi\Services\ActionSuivi::
        // creer) n'applique pas ce defaut lui-meme (signature inchangee,
        // jamais reecrite) : traduction du contexte HTTP/auth, pas une
        // regle de gestion.
        $donnees = $request->validated();
        $donnees['assigne_par'] = $donnees['assigne_par'] ?? $auteur->getKey();

        $action = $this->service->creer($donnees, $auteur);

        $action->loadMissing(self::RELATIONS);

        return (new ActionResource($action))->response()->setStatusCode(201);
    }

    public function update(EcritureActionPartielleRequest $request, int $id): JsonResponse
    {
        $action = ActionSuiviModele::query()->findOrFail($id);

        $this->authorize('update', $action);

        $auteur = $this->utilisateurCourant($request);

        if ($request->filled('echeance')) {
            $action = $this->service->reporter($action, $request->validated('echeance'), $auteur);
        } elseif ($request->validated('statut') === 'annulee') {
            $action = $this->service->annuler($action, (string) $request->validated('motif'), $auteur);
        } else {
            $champs = array_intersect_key($request->validated(), array_flip(['libelle', 'priorite']));
            $action = $this->service->modifier($action, $champs, $auteur);
        }

        $action->loadMissing(self::RELATIONS);

        return (new ActionResource($action))->response();
    }

    public function realiser(RealisationActionRequest $request, int $id): JsonResponse
    {
        $action = ActionSuiviModele::query()->findOrFail($id);

        $this->authorize('update', $action);

        $action = $this->service->realiser(
            $action,
            $this->utilisateurCourant($request),
            $request->validated('activite_id'),
        );

        $action->loadMissing(self::RELATIONS);

        return (new ActionResource($action))->response();
    }

    /**
     * API-L3 : « au : 422 si au < du. » Regle de FORME, verifiee UNIQUEMENT
     * quand les deux bornes sont fournies ensemble.
     */
    private function garantirBornesCoherentes(Request $request): void
    {
        $du = $request->query('du');
        $au = $request->query('au');

        if ($du !== null && $au !== null && $au < $du) {
            throw ValidationException::withMessages([
                'au' => ['La borne haute (au) doit etre posterieure ou egale a la borne basse (du).'],
            ]);
        }
    }

    /**
     * GET /suivi/actions — filtres de query string, extraits de index()
     * pour rester sous le seuil de longueur de methode (PHPMD
     * ExcessiveMethodLength) : chaque filtre RESTREINT la requete deja
     * cloisonnee par ActionSuiviModele::visiblesPar(), jamais ne l'elargit.
     *
     * @param  Builder<ActionSuiviModele>  $requete
     */
    private function appliquerFiltres(Builder $requete, Request $request): void
    {
        if (($responsableId = $request->integer('responsable_id')) > 0) {
            // Hors perimetre : page vide, jamais 403 (meme regle que
            // commercial_id sur GET /suivi/affectations).
            $requete->where('responsable_id', $responsableId);
        }

        if (($statut = $request->query('statut')) !== null) {
            $requete->where('statut', $statut);
        }

        if ($request->has('en_retard')) {
            $this->appliquerFiltreEnRetard($requete, $request->boolean('en_retard'));
        }

        if (($pisteId = $request->integer('piste_id')) > 0) {
            $requete->where('piste_id', $pisteId);
        }

        if (($affectationId = $request->integer('affectation_id')) > 0) {
            $requete->where('affectation_id', $affectationId);
        }

        if (($activiteId = $request->integer('activite_id')) > 0) {
            $requete->where(function (Builder $sous) use ($activiteId): void {
                $sous->where('activite_origine_id', $activiteId)
                    ->orWhere('activite_realisation_id', $activiteId);
            });
        }

        if (($du = $request->query('du')) !== null) {
            $requete->whereDate('echeance', '>=', $du);
        }

        if (($au = $request->query('au')) !== null) {
            $requete->whereDate('echeance', '<=', $au);
        }
    }

    /**
     * API-L3 GET /suivi/actions?en_retard : « en_retard = statut dans
     * { a_faire, en_cours } ET echeance < aujourd'hui. » DEFINITION UNIQUE,
     * partagee avec ActionResource::enRetard() et
     * Modules\Suivi\Models\ActionSuivi::STATUTS_OUVERTS.
     *
     * @param  Builder<ActionSuiviModele>  $requete
     */
    private function appliquerFiltreEnRetard(Builder $requete, bool $enRetard): void
    {
        $aujourdhui = Carbon::today()->toDateString();

        if ($enRetard) {
            $requete->whereIn('statut', ActionSuiviModele::STATUTS_OUVERTS)
                ->whereDate('echeance', '<', $aujourdhui);

            return;
        }

        $requete->where(function (Builder $sous) use ($aujourdhui): void {
            $sous->whereNotIn('statut', ActionSuiviModele::STATUTS_OUVERTS)
                ->orWhereDate('echeance', '>=', $aujourdhui);
        });
    }
}
