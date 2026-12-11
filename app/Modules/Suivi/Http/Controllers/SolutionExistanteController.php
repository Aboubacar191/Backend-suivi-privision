<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Tiers;
use Modules\Suivi\Http\Requests\EcritureEnvironnementRequest;
use Modules\Suivi\Http\Resources\SolutionExistanteResource;
use Modules\Suivi\Models\SolutionExistante;
use Modules\Suivi\Services\SolutionExistante as ServiceSolutionExistante;

/**
 * API-L3 tag Environnement — GET+POST /suivi/tiers/{id}/environnement
 * (mission dev-backend, ecran 22 « Synthese » de la fiche tiers, bloc
 * « Environnement actuel », demande validee par l'utilisateur le
 * 2026-10-07 ; ECRITURE ajoutee le meme jour, bouton « Ajouter une
 * solution » du frontend).
 *
 * suivi_solution_existante etait deja migree (ARCHI-L3 § modele_donnees,
 * AMB-L3-02) avec son modele, sa Policy et sa factory, mais AUCUNE route ne
 * l'exposait. index() publie la LECTURE (livree en premier) ; store()
 * publie desormais la CREATION. AUCUN PATCH/DELETE n'est ajoute : ils
 * restent une mission ulterieure separee, non anticipee.
 *
 * Autorisation de index() : MEME REGIME QUE Modules\Suivi\Http\Controllers\
 * SpectreTiersController::show — instance NON PERSISTEE portant
 * tiers_id/filiale_id, pour que SolutionExistantePolicy::view() (deja
 * livree, jamais reecrite) applique le meme predicat que SpectrePolicy
 * (detention du compte OU piste active chez ce tiers — Modules\Suivi\
 * Models\Concerns\AccessibleParTiersCommercial, « SolutionExistantePolicy
 * suit le regime de SpectrePolicy sur le tiers », docblock du modele).
 *
 * Autorisation de store() : DOUBLE GARDE, meme principe que
 * Modules\Core\Http\Controllers\ContactController::store (« TiersPolicy::view
 * garantit que l'appelant VOIT ce tiers precis, ContactPolicy::create
 * garantit que son ROLE peut creer »), MAIS la premiere garde est ICI
 * SolutionExistantePolicy::view (et non TiersPolicy::view) : ADR-L3-06
 * impose que « SolutionExistantePolicy suit le regime de SpectrePolicy sur
 * le tiers » (detention du compte OU piste active chez ce tiers) pour TOUTE
 * action sur ce sous-objet, un regime PLUS ETROIT et distinct de
 * TiersPolicy::view (qui ne verifie que titulaire_id/equipe/filiale du
 * TIERS lui-meme, pas la detention du COMPTE). Utiliser TiersPolicy::view
 * ici laisserait creer une solution pour un tiers VU mais pas COMMERCIALEMENT
 * DETENU par l'appelant (ex. un commercial qui voit le tiers via son
 * equipe sans porter de piste active dessus), ce qui contredirait le GET
 * voisin. Les deux approches divergent donc deliberement sur ce point ; le
 * regime SolutionExistante (plus etroit) est retenu pour rester COHERENT
 * avec index() plutot qu'avec ContactPolicy, un contact n'ayant pas
 * d'equivalent « detention de compte ».
 *
 * Controleur MINCE (CLAUDE.md § 2) : aucune regle de gestion ici, la seule
 * logique de index() est la projection categorieSolution deja chargee par
 * with() ; store() delegue integralement a Modules\Suivi\Services\
 * SolutionExistante::creer().
 */
class SolutionExistanteController extends ControllerAbstrait
{
    public function __construct(private readonly ServiceSolutionExistante $service) {}

    public function index(Request $request, int $tiersId): JsonResponse
    {
        $tiers = Tiers::query()->findOrFail($tiersId);

        $this->authorize('view', new SolutionExistante([
            'tiers_id' => $tiers->getKey(),
            'filiale_id' => $tiers->filiale_id,
        ]));

        $query = SolutionExistante::query()
            ->where('tiers_id', $tiers->getKey())
            ->with('categorieSolution');

        $page = $query->orderBy('id')->paginate($this->parPage($request));

        return $this->paginee($page, SolutionExistanteResource::class, $request);
    }

    public function store(EcritureEnvironnementRequest $request, int $tiersId): JsonResponse
    {
        $tiers = Tiers::query()->findOrFail($tiersId);

        $this->authorize('view', new SolutionExistante([
            'tiers_id' => $tiers->getKey(),
            'filiale_id' => $tiers->filiale_id,
        ]));
        $this->authorize('create', SolutionExistante::class);

        $solution = $this->service->creer($tiers, $request->validated(), $this->utilisateurCourant($request));
        $solution->load('categorieSolution');

        return (new SolutionExistanteResource($solution))->response()->setStatusCode(201);
    }
}
