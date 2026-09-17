<?php

namespace Modules\Suivi\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * CORRECTIF (mission BACKEND-L3c2) — CLAUDE.md § 3 : « chaque endpoint
 * passe par une Policy ». GET /suivi/portefeuilles/charge portait son
 * autorisation dans ChargePortefeuilleController (RolesCumules appele
 * directement, AuthorizationException levee a la main) : exactement la
 * meme faute qui a produit BUG-L1-14 sur PistePolicy (une regle de droit
 * ecrite hors du seul endroit ou on la relit). Deplacee ICI, sans aucun
 * changement de comportement observable.
 *
 * PAS DE MODELE ELOQUENT DEDIE : cette vue AGREGE plusieurs commerciaux, il
 * n'existe aucune ligne unique a autoriser (ni Policy::view, ni instance).
 * L'ability est donc de la MEME NATURE qu'un viewAny() des cinq Policies
 * deja livrees (AffectationComptePolicy::viewAny, DemandeAttributionPolicy::
 * viewAny, ActionSuiviPolicy::viewAny) : elle repond a « ce role a-t-il le
 * droit de LISTER quelque chose de ce type », pas « ce role a-t-il le
 * droit sur CET element ». Elle est enregistree sur la classe de SERVICE
 * deja livree Modules\Suivi\Services\ChargePortefeuille (Gate::policy()
 * accepte n'importe quelle classe, pas seulement un modele Eloquent) :
 * aucun modele n'est invente pour ce seul besoin d'autorisation.
 *
 * ADMIN_GROUPE : VOLONTAIREMENT ACCORDE ICI, A LA DIFFERENCE DES BRANCHES
 * D'ECRITURE DES CINQ AUTRES POLICIES. API-L3 operationId=
 * listerChargePortefeuilles est EXPLICITE : « admin_groupe : ensemble vide
 * par perimetreCommercial » — c'est le contrat, pas ce fichier, qui decide
 * que ce role ne produit PAS de 403 sur cette vue, exactement comme
 * AffectationComptePolicy::viewAny et DemandeAttributionPolicy::viewAny
 * accordent deja admin_groupe (page vide ensuite, jamais un refus). Le vide
 * observe pour admin_groupe vient de
 * ChargePortefeuilleController::requeteCommerciauxVisibles(), qui ne lui
 * ouvre AUCUNE branche (comportement INCHANGE par ce correctif) : la
 * fermeture reste la, seulement deplacee de « avant la Policy » (l'ancien
 * ROLES_AUTORISES incluait deja admin_groupe) a « apres la Policy ».
 * Refuser ici transformerait un 200 a page vide en 403 pour ce role : une
 * REGRESSION que la mission interdit explicitement.
 *
 * ZERO APPEL a la methode d'ensemble de STRUCTURE d'Utilisateur (celle
 * qu'expose ExposeFilialesAutorisees, ARCHI-L1-ADDENDUM, ADR-L1-11 point 2,
 * invariant de non-contamination) : cette ability ne juge qu'un ROLE, elle
 * ne compare aucun ensemble de filiales — le perimetre reel (equipe,
 * filiale, filiales supervisees) reste tranche par
 * requeteCommerciauxVisibles() dans le controleur, pas ici.
 */
class ChargePortefeuillePolicy
{
    /**
     * Vue d'ENCADREMENT (ARB-L3-03) : un commercial lit son PROPRE
     * portefeuille par GET /suivi/affectations?commercial_id=lui, jamais la
     * charge de ses pairs — donc AUCUNE branche 'commercial' ici, seul
     * octroi conditionnel au ROLE porte (RolesCumules::unAuMoins), comme
     * chaque viewAny() des cinq Policies deja livrees.
     */
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            'commercial' => false,
            default => false,
        });
    }
}
