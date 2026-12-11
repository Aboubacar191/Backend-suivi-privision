<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Requests\EcritureContactPartielleRequest;
use Modules\Core\Http\Requests\EcritureContactRequest;
use Modules\Core\Http\Resources\ContactResource;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Tiers;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Core\Services\ServiceContact;

/**
 * API-L2 tag Contacts — GET/POST /tiers/{id}/contacts, PATCH /contacts/{id}.
 * Le tiers du chemin est la SEULE source de tiers_id et de filiale_id
 * (Modules\Core\Services\ServiceContact::creer()).
 */
class ContactController extends ControllerAbstrait
{
    public function __construct(private readonly ServiceContact $service) {}

    public function indexGlobal(Request $request): JsonResponse
    {
        // Audit du 2026-12-03 — aucun authorize() ici (seule route de ce
        // controleur dans ce cas) : le Global Scope de filiale (Contact::
        // AppartientAFiliale) empechait deja toute fuite INTER-filiale,
        // mais N'IMPORTE QUEL role authentifie pouvait lister les contacts
        // de SA PROPRE filiale sans aucune verification de permission
        // (CLAUDE.md regle 3 : chaque endpoint passe par une Policy).
        $this->authorize('viewAny', Contact::class);

        $request->validate([
            'titulaire_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $query = Contact::query()->with(['tiers', 'fonctionDecisionnelle']);

        // Audit du 2026-12-03 — meme correction que TiersController::index() :
        // ContactPolicy::view() restreint responsable_commercial a
        // Contact::releveDeLequipe() (titulaire du tiers dans SA SEULE
        // equipe), jamais applique ici auparavant.
        $utilisateurCourant = $this->utilisateurCourant($request);

        if (
            RolesCumules::unRoleParmi($utilisateurCourant, ['responsable_commercial'])
            && ! RolesCumules::unRoleParmi($utilisateurCourant, ['dg_filiale', 'dirigeant_groupe', 'admin_groupe'])
        ) {
            $equipeId = $utilisateurCourant->equipe_id;

            $query->where(fn ($q) => $equipeId !== null
                ? $q->whereHas('tiers.titulaire', fn ($sous) => $sous->where('equipe_id', $equipeId))
                : $q->whereRaw('1 = 0'));
        }

        $query->where('actif', $request->has('actif') ? $request->boolean('actif') : true);

        // Audit du 2026-12-03 (bascule Mode Commercial/Manager, ecran
        // Contacts) — un contact n'a pas de titulaire propre (Contact::
        // appartientAuTitulaire), son titulaire est celui du TIERS auquel
        // il appartient : filtre via une sous-requete sur core_tiers,
        // jamais une jointure N+1.
        if (($titulaireId = $request->integer('titulaire_id')) > 0) {
            $query->whereIn('tiers_id', Tiers::query()->where('titulaire_id', $titulaireId)->select('id'));
        }

        if ($q = $request->query('q')) {
            $terme = '%'.mb_strtolower(trim((string) $q)).'%';
            $query->where(function ($sub) use ($terme): void {
                $sub->whereRaw('LOWER(nom) LIKE ?', [$terme])
                    ->orWhereRaw('LOWER(prenom) LIKE ?', [$terme])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$terme])
                    ->orWhereRaw('LOWER(fonction) LIKE ?', [$terme]);
            });
        }

        $page = $query->orderBy('nom')->paginate($this->parPage($request));

        return $this->paginee($page, ContactResource::class, $request);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $contact = Contact::query()->with(['tiers', 'fonctionDecisionnelle'])->findOrFail($id);

        if ($contact->tiers !== null) {
            $this->authorize('view', $contact->tiers);
        }

        return (new ContactResource($contact))->response();
    }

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
