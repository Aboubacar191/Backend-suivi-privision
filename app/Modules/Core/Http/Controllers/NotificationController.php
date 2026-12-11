<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Core\Http\Resources\NotificationResource;
use Modules\Core\Models\Notification;
use Modules\Core\Rules\BooleenRequete;
use Modules\Core\Services\LectureNotification;

/**
 * API-L7 tag Notifications — GET /notifications, GET /notifications/
 * compteur, POST /notifications/{id}/lu, POST /notifications/lues
 * (EF-13.1 a EF-13.5, ADR-L7-01, ADR-L7-02, ADR-L7-06 a ADR-L7-08).
 *
 * CONTROLEUR MINCE (CLAUDE.md § 2) : aucune requete base, aucun calcul —
 * le filtre discriminant (destinataire_id) vit dans Modules\Core\Models\
 * Notification::visiblesPar(), le marquage dans Modules\Core\Services\
 * LectureNotification.
 *
 * AUCUNE ROUTE DELETE (ADR-L7-06) : une notification se lit puis se purge
 * par la tache planifiee, elle ne se supprime pas a la main.
 */
class NotificationController extends ControllerAbstrait
{
    /** @var list<string> */
    private const TYPES = [
        'affectation_compte', 'affectation_piste', 'action_assignee',
        'devis_a_valider', 'devis_valide', 'devis_rejete',
        'conversion_a_valider', 'commentaire_supervision',
        'action_echeance_proche', 'action_en_retard', 'piste_dormante',
        'devis_validite_proche', 'score_perime', 'statut_periode_degrade',
    ];

    public function __construct(private readonly LectureNotification $lecture) {}

    /**
     * API-L7 operationId=listerNotifications — SANS AUCUN MIDDLEWARE
     * module: (notifications disponibles dans les trois modes de
     * deploiement). FILTRE DISCRIMINANT destinataire_id D'ABORD
     * (Notification::visiblesPar), Global Scope de filiale ENSUITE en
     * defense en profondeur. TRI IMPOSE : created_at DESC, id DESC.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('voirLesSiennes', Notification::class);

        $utilisateur = $this->utilisateurCourant($request);

        $donnees = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'par_page' => ['sometimes', 'integer', 'min:1'],
            'lu' => ['sometimes', new BooleenRequete],
            'type' => ['sometimes', 'string', 'in:'.implode(',', self::TYPES)],
            'du' => ['sometimes', 'date_format:Y-m-d'],
            'au' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:du'],
        ]);

        $page = Notification::visiblesPar($utilisateur)
            // $request->boolean(), pas $donnees['lu'] (chaine de requete
            // brute non convertie par BooleenRequete) : '0'/'false' est un
            // STRING NON VIDE, donc VRAI dans un ternaire PHP — ?lu=false
            // aurait pris la branche whereNotNull() par erreur. BUG REEL,
            // meme cause que PipelineController::validerFiltres (2026-09-30).
            ->when(array_key_exists('lu', $donnees), fn ($requete) => $request->boolean('lu')
                ? $requete->whereNotNull('lu_at')
                : $requete->whereNull('lu_at'))
            ->when(isset($donnees['type']), fn ($requete) => $requete->where('type', $donnees['type']))
            ->when(isset($donnees['du']), fn ($requete) => $requete->whereDate('created_at', '>=', $donnees['du']))
            ->when(isset($donnees['au']), fn ($requete) => $requete->whereDate('created_at', '<=', $donnees['au']))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->parPage($request));

        return $this->paginee($page, NotificationResource::class, $request);
    }

    /**
     * API-L7 operationId=compterNotificationsNonLues — ROUTE LA PLUS
     * APPELEE DU PROJET. UNE SEULE REQUETE SQL, UN SEUL COUNT : lu_at IS
     * NULL ET canal = 'application' EXPLICITEMENT (ARB-L7-03 — le CHECK de
     * table interdit un lu_at sur une ligne 'email', qui apparaitrait donc
     * a jamais dans un compte non filtre sur le canal).
     */
    public function compteur(Request $request): JsonResponse
    {
        $this->authorize('voirLesSiennes', Notification::class);

        $utilisateur = $this->utilisateurCourant($request);

        $nonLues = Notification::visiblesPar($utilisateur)
            ->whereNull('lu_at')
            ->where('canal', 'application')
            ->count();

        return response()->json(['non_lues' => $nonLues]);
    }

    /**
     * API-L7 operationId=marquerNotificationLue — LA RECHERCHE S'EXECUTE
     * SOUS LE FILTRE DISCRIMINANT (visiblesPar) ET LE GLOBAL SCOPE DE
     * FILIALE, DONC AVANT authorize() : le code observe est 404 — JAMAIS
     * 403 — des que l'appelant n'est pas le destinataire, Y COMPRIS pour
     * dg_filiale, dirigeant_groupe et admin_groupe (invariant 2 du
     * contrat). ->whereNumber('id') sur la route rend un {id} non
     * numerique en 404, jamais un 500.
     */
    public function marquerLu(Request $request, int $id): Response
    {
        $utilisateur = $this->utilisateurCourant($request);

        $notification = Notification::visiblesPar($utilisateur)->findOrFail($id);

        $this->authorize('voir', $notification);

        $this->lecture->marquerLue($notification);

        return response()->noContent();
    }

    /**
     * API-L7 operationId=marquerToutesNotificationsLues — UNE SEULE
     * REQUETE UPDATE, JAMAIS UNE BOUCLE. AUCUN 409 : un ensemble deja vide
     * est un succes.
     */
    public function marquerToutesLues(Request $request): Response
    {
        $this->authorize('voirLesSiennes', Notification::class);

        $utilisateur = $this->utilisateurCourant($request);

        $this->lecture->marquerToutesLues($utilisateur);

        return response()->noContent();
    }
}
