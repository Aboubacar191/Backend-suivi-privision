<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Resources\JournalAuditResource;
use Modules\Core\Http\Resources\JournalAuditTiersResource;
use Modules\Core\Models\JournalAudit as JournalAuditModele;
use Modules\Core\Models\Tiers;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * Ecran s35 « Journal d'audit » — GET /journal-audit. AJOUTE HORS DU CONTRAT
 * API-L1 D'ORIGINE le 2026-10-01 (decision utilisateur : « le journal audit
 * est pour les admins, admin filiale voit le trafic de sa filiale et admin
 * groupe voit le trafic du groupe »), meme demarche que
 * ParametreFilialeController (service/table dejaexistants, aucune route ne
 * les exposait).
 *
 * Perimetre : JournalAuditPolicy::viewAny reserve l'ecran a admin_groupe et
 * dg_filiale (administrateur_filiale, qui portait ce droit jusqu'au
 * 13/10/2026, est SUPPRIME le 14/10/2026 — decision utilisateur,
 * docs/decisions.md ; la capacite est REPORTEE SUR dg_filiale). core.
 * journal_audit n'a PAS de filiale_id (derogation motivee sur le modele :
 * un refus de perimetre concerne par definition une filiale que l'appelant
 * n'a pas le droit de voir) — le filtre se fait donc PAR ACTEUR
 * (utilisateur_id -> filiale_id), jamais par un filiale_id absent de la
 * table :
 *   - dg_filiale : uniquement les lignes dont l'acteur appartient a SA
 *     filiale (son propre trafic de filiale, rien d'une autre) ;
 *   - admin_groupe : aucun filtre, « le trafic du groupe » entier — y compris
 *     les lignes dont l'acteur est lui-meme un compte groupe (filiale_id
 *     NULL) ou dont l'objet_id n'a pas d'acteur authentifie (contexte
 *     console) : un filtre par filialesAutorisees() les aurait exclues a
 *     tort (NULL n'est jamais IN (...)), alors que « le groupe » les couvre
 *     par definition.
 *
 * API-L2 operationId=listerJournalAuditTiers, GET /tiers/{id}/journal-audit —
 * AJOUTE le 08/10/2026 (onglet « Historique » de la fiche tiers, ecran 26,
 * demande validee par l'utilisateur). ROUTE INDEPENDANTE de index()
 * ci-dessus : AUCUN RECOURS A JournalAuditPolicy::viewAny, NON REOUVERTE,
 * NON ELARGIE. Voir pourTiers() ci-dessous pour le detail de securite.
 */
class JournalAuditController extends ControllerAbstrait
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', JournalAuditModele::class);

        $utilisateur = $this->utilisateurCourant($request);

        $requete = JournalAuditModele::query()->with('utilisateur.filiale')->orderByDesc('date');

        if (! RolesCumules::unRoleParmi($utilisateur, ['admin_groupe'])) {
            // Seul dg_filiale atteint cette branche (seul autre role
            // autorise par la Policy) : son propre trafic de filiale.
            $requete->whereHas('utilisateur', fn ($q) => $q->where('filiale_id', $utilisateur->filiale_id));
        }

        $page = $requete->paginate($this->parPage($request));

        return $this->paginee($page, JournalAuditResource::class, $request);
    }

    /**
     * API-L2 operationId=listerJournalAuditTiers — historique de modification
     * d'UN tiers (diff avant/apres, ex. « Effectif : 1 380 -> 1 450 »).
     *
     * SURETE DE CETTE OUVERTURE (a lire avant de la confondre avec une
     * regression de JournalAuditPolicy, qui reste INCHANGEE et INTACTE) :
     * core_journal_audit est TRANSVERSE et SANS filiale_id (derogation
     * motivee du modele) — c'est pour cela que index() ci-dessus filtre PAR
     * ACTEUR et reste reserve aux admins. Ici, le filtrage protecteur est
     * D'UNE AUTRE NATURE : on ne liste JAMAIS le journal, on ne rend QUE les
     * lignes dont objet_type='tiers' ET objet_id=$tiersId. $tiersId est
     * RESOLU puis AUTORISE EN AMONT par TiersPolicy::view (MEME Policy, MEME
     * Global Scope de filiale que TiersController::show) : l'appelant ne
     * peut donc demander l'historique que d'un tiers qu'il voit deja dans
     * son integralite. Aucun filiale_id n'est necessaire sur la requete de
     * journal_audit elle-meme : le filtrage PAR OBJET suffit, la fuite
     * transverse que JournalAuditPolicy::viewAny existe pour empecher ne
     * peut pas se produire ici (une seule entite est jamais interrogee,
     * jamais une liste libre).
     *
     * PERIMETRE DE LA MISSION : objet_type='tiers' uniquement. Les
     * modifications de contacts, d'affectations ou de devis lies a ce tiers
     * sont des objets distincts, HORS PERIMETRE (a traiter separement si un
     * jour demande).
     *
     * MINIMISATION DES CHAMPS (CLAUDE.md § 4, liste blanche) :
     * JournalAuditTiersResource retire ip (donnee forensique, pas
     * commerciale) et reduit utilisateur a id/nom/prenom
     * (UtilisateurResumeResource) — pas d'e-mail, pas de filiale.
     *
     * findOrFail() + TiersPolicy::view() : un tiers inexistant OU hors
     * perimetre rend 404 indistinctement (meme convention que
     * TiersController::show), jamais 403 (pas d'oracle d'enumeration).
     */
    public function pourTiers(Request $request, int $tiersId): JsonResponse
    {
        $tiers = Tiers::query()->findOrFail($tiersId);

        $this->authorize('view', $tiers);

        $page = JournalAuditModele::query()
            ->where('objet_type', 'tiers')
            ->where('objet_id', $tiers->getKey())
            ->with('utilisateur')
            ->orderByDesc('date')
            ->paginate($this->parPage($request));

        return $this->paginee($page, JournalAuditTiersResource::class, $request);
    }
}
