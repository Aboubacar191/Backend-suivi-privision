<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Requests\EcritureContactPartielleRequest;
use Modules\Core\Http\Requests\EcritureContactRequest;
use Modules\Core\Http\Resources\ContactResource;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Tiers;
use Modules\Core\Services\ServiceContact;

/**
 * API-L2 tag Contacts — GET/POST /tiers/{id}/contacts, PATCH /contacts/{id}.
 * Le tiers du chemin est la SEULE source de tiers_id et de filiale_id
 * (Modules\Core\Services\ServiceContact::creer()).
 */
class ContactController extends ControllerAbstrait
{
    public function __construct(private readonly ServiceContact $service) {}

    public function index(Request $request, int $tiersId): JsonResponse
    {
        $tiers = Tiers::query()->findOrFail($tiersId);

        $this->authorize('view', $tiers);

        // Pas de request->validate(['actif' => 'boolean']) : la regle
        // Laravel 'boolean' n'accepte QUE {true,false,0,1,'0','1'}, pas les
        // chaines de requete 'true'/'false' qu'un client HTTP envoie
        // naturellement. $request->boolean() (ci-dessous), lui, les
        // interprete correctement — meme convention que
        // Modules\Core\Http\Controllers\EquipeController::index() (L1).
        $query = Contact::query()->where('tiers_id', $tiers->getKey())->with('fonctionDecisionnelle');

        // API-L2 listerContactsTiers : « Absent : seuls les contacts actifs.
        // true : idem. false : seuls les desactives. »
        $query->where('actif', $request->has('actif') ? $request->boolean('actif') : true);

        $page = $query->orderBy('nom')->paginate($this->parPage($request));

        return $this->paginee($page, ContactResource::class, $request);
    }

    public function store(EcritureContactRequest $request, int $tiersId): JsonResponse
    {
        $tiers = Tiers::query()->findOrFail($tiersId);

        // Double garde volontaire : TiersPolicy::view() garantit que
        // l'appelant VOIT ce tiers precis (ownership), ContactPolicy::create()
        // garantit que son ROLE peut creer un contact. ContactPolicy::create()
        // seule ne verifierait aucune appartenance, faute d'instance de
        // Contact a ce stade (il n'existe pas encore).
        $this->authorize('view', $tiers);
        $this->authorize('create', Contact::class);

        $contact = $this->service->creer($tiers, $request->validated(), $this->utilisateurCourant($request));

        return (new ContactResource($contact))->response()->setStatusCode(201);
    }

    public function update(EcritureContactPartielleRequest $request, int $id): JsonResponse
    {
        $contact = Contact::query()->findOrFail($id);

        $this->authorize('update', $contact);

        $contact = $this->service->modifier($contact, $request->validated(), $this->utilisateurCourant($request));

        return (new ContactResource($contact))->response();
    }
}
