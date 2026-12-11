<?php

namespace Modules\Core\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * ARCHI-L1 § matrice_droits_L1.utilisateurs_et_roles (CDC § 6, recopiee).
 * commercial : — . responsable_commercial : L (son equipe). dg_filiale :
 * L (sa filiale). dirigeant_groupe : — (AUCUN acces, meme dans son
 * perimetre — consequence explicite, contre-intuitive). admin_groupe :
 * C L M A.
 *
 * Le tiret d'admin_groupe n'existe pas sur cette ligne : il a bien tous les
 * droits. C'est CA-19 qui porte l'absence d'octroi sur le CONTENU
 * COMMERCIAL (tiers, piste, devis...), une ligne differente de la matrice,
 * hors perimetre de cette Policy (L2).
 *
 * ADDENDUM 1 — SUPPRESSION d'administrateur_filiale, REPORT SUR dg_filiale
 * (decision utilisateur du 14/10/2026, docs/decisions.md, qui REMPLACE
 * l'ADDENDUM du 13/10/2026). Le role administrateur_filiale avait obtenu
 * C(restreint) L M(restreint) sur sa propre filiale ; il est PUREMENT ET
 * SIMPLEMENT SUPPRIME (un seul compte le portait en base, reattribue a
 * dg_filiale par une commande dediee AVANT la suppression, voir
 * RolesSeeder). dg_filiale, qui n'avait jusqu'ici que L sur cette ligne,
 * obtient desormais EXACTEMENT LA MEME EXTENSION C(restreint) M(restreint)
 * que portait administrateur_filiale : creation/modification bornees a SA
 * PROPRE filiale, roles attribuables bornes aux roles de filiale (jamais
 * admin_groupe ni dirigeant_groupe — escalade de privilege sinon). Le
 * "(restreint)" garde son sens d'origine : create()/update() ci-dessous ne
 * portent que le controle DE NIVEAU ACTEUR possible a ce niveau (aucune
 * Policy Laravel ne recoit le payload de la requete a la creation) ; le
 * VRAI perimetre (filiale forcee, roles attribuables bornes) est applique
 * par Modules\Core\Services\ServiceCompteUtilisateur::agitEnDgFilialeRestreint(),
 * seul point qui recoit a la fois l'auteur ET le payload. dg_filiale
 * N'OBTIENT TOUJOURS PAS A sur cette ligne : desactiver() reste reserve a
 * admin_groupe pour ce role (voir ADDENDUM 2 pour une ouverture DIFFERENTE
 * et bornee, a responsable_commercial).
 *
 * ADDENDUM 2 — responsable_commercial gere les comptes commercial de SA
 * PROPRE EQUIPE (decision utilisateur du 14/10/2026, docs/decisions.md),
 * capacite NOUVELLE et INDEPENDANTE de l'ADDENDUM 1. Il peut desormais
 * creer() un compte commercial, et modifier()/desactiver() un compte
 * commercial EXISTANT — mais UNIQUEMENT dans SON EQUIPE (equipe_id), et
 * UNIQUEMENT pour une cible qui porte EXCLUSIVEMENT le role commercial
 * (RolesCumules::porteUniquement) : jamais un pair responsable_commercial,
 * jamais un dg_filiale, jamais un compte qui cumule un second role. RG-23
 * (desactiver(), historiquement admin_groupe SEUL) N'EST PAS ABROGEE pour
 * les autres roles : elle est ELARGIE a ce cas precis et borne. Le VRAI
 * perimetre de create() (filiale ET equipe forcees, role attribuable borne
 * a 'commercial' seul) est applique par ServiceCompteUtilisateur — meme
 * raison qu'a l'ADDENDUM 1, aucune instance cible n'existe encore a la
 * creation.
 */
class UtilisateurPolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'admin_groupe', 'dg_filiale' => true,
            'responsable_commercial' => $utilisateur->equipe_id !== null,
            default => false,
        });
    }

    public function view(Utilisateur $utilisateur, Utilisateur $cible): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'admin_groupe' => true,
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $cible->filiale_id,
            'responsable_commercial' => $utilisateur->equipe_id !== null && $utilisateur->equipe_id === $cible->equipe_id,
            default => false,
        });
    }

    /**
     * dg_filiale : controle DE NIVEAU ACTEUR seulement (ADDENDUM 1) — le
     * vrai perimetre (filiale forcee, roles attribuables bornes aux roles
     * de filiale) est verifie par ServiceCompteUtilisateur::creer().
     *
     * responsable_commercial (ADDENDUM 2) : meme principe, borne a
     * l'existence d'une equipe — un responsable sans equipe ne peut rien
     * creer. Le vrai perimetre (filiale ET equipe forcees, role attribuable
     * borne a 'commercial' seul) est lui aussi verifie par
     * ServiceCompteUtilisateur::creer().
     */
    public function create(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'admin_groupe', 'dg_filiale' => true,
            'responsable_commercial' => $utilisateur->equipe_id !== null,
            default => false,
        });
    }

    /**
     * dg_filiale (ADDENDUM 1) : meme filiale que la cible, ET la cible ne
     * doit PORTER AUCUN role groupe (admin_groupe, dirigeant_groupe)
     * actuellement. Cette seconde garde est necessaire ET distincte de
     * l'egalite de filiale : admin_groupe et dirigeant_groupe peuvent avoir
     * un filiale_id renseigne ou non (core_utilisateur.filiale_id est
     * nullable pour les deux), donc une coincidence de filiale_id ne suffit
     * jamais a elle seule a exclure un compte groupe — garde INCHANGEE par
     * rapport a administrateur_filiale, seul le nom du role porteur change.
     *
     * responsable_commercial (ADDENDUM 2) : meme equipe que la cible, ET la
     * cible doit porter EXCLUSIVEMENT le role commercial
     * (RolesCumules::porteUniquement) — garde PLUS STRICTE que celle de
     * dg_filiale, volontairement : la capacite de responsable_commercial
     * est bornee a la gestion operationnelle de SON equipe de commerciaux,
     * jamais a un pair ou a un superieur, meme dans la meme equipe.
     */
    public function update(Utilisateur $utilisateur, Utilisateur $cible): bool
    {
        if (RolesCumules::unRoleParmi($utilisateur, ['admin_groupe'])) {
            return true;
        }

        if (RolesCumules::unRoleParmi($utilisateur, ['dg_filiale'])) {
            return $utilisateur->filiale_id !== null
                && $utilisateur->filiale_id === $cible->filiale_id
                && ! $cible->hasAnyRole(['admin_groupe', 'dirigeant_groupe']);
        }

        if (RolesCumules::unRoleParmi($utilisateur, ['responsable_commercial'])) {
            return $utilisateur->equipe_id !== null
                && $utilisateur->equipe_id === $cible->equipe_id
                && RolesCumules::porteUniquement($cible, 'commercial');
        }

        return false;
    }

    /**
     * RG-23 — la desactivation d'un compte QUELCONQUE reste reservee a
     * admin_groupe (inchange, acces total). ELARGIE (ADDENDUM 2, decision
     * utilisateur du 14/10/2026) a responsable_commercial, MAIS UNIQUEMENT
     * pour un commercial de SA PROPRE EQUIPE qui ne porte QUE ce role —
     * EXACTEMENT LA MEME GARDE que la branche responsable_commercial de
     * update() ci-dessus. RG-23 n'est pas abrogee pour les autres roles,
     * elle est elargie a ce cas precis et borne. dg_filiale n'obtient PAS
     * cette capacite (il ne l'avait pas non plus a l'epoque
     * d'administrateur_filiale, ADDENDUM 1 : aucun changement sur ce point).
     */
    public function desactiver(Utilisateur $utilisateur, Utilisateur $cible): bool
    {
        if (RolesCumules::unRoleParmi($utilisateur, ['admin_groupe'])) {
            return true;
        }

        if (RolesCumules::unRoleParmi($utilisateur, ['responsable_commercial'])) {
            return $utilisateur->equipe_id !== null
                && $utilisateur->equipe_id === $cible->equipe_id
                && RolesCumules::porteUniquement($cible, 'commercial');
        }

        return false;
    }

    /**
     * Miroir STRICT de desactiver() ci-dessus — decision utilisateur du
     * 2026-12-05 (ajout de POST /utilisateurs/{id}/reactiver, auparavant
     * absent : aucune route ne permettait de reactiver un compte, pour
     * aucun role). Memes roles, meme perimetre, AUCUNE extension a
     * dg_filiale : ouvrir reactiver() a un role qui ne peut pas desactiver
     * rouvrirait exactement la faille que RG-23 ferme (n'importe qui
     * pourrait annuler une desactivation qu'il n'a pas le droit de
     * prononcer lui-meme). Delegue litteralement a desactiver() pour
     * garantir que les deux regles ne divergent jamais avec le temps.
     */
    public function reactiver(Utilisateur $utilisateur, Utilisateur $cible): bool
    {
        return $this->desactiver($utilisateur, $cible);
    }

    /**
     * ARCHI-L1 § filtres_cumules.filtre_3_role._consequences_a_ne_pas_deviner
     * — « dirigeant_groupe lit SON perimetre et seulement le sien :
     * GET /utilisateurs/{id}/perimetre est autorise si {id} est lui-meme,
     * 403 sinon. »
     *
     * ARCHI-L1-ADDENDUM, ADR-L1-12 — cette methode porte SEULE la ligne
     * perimetres_de_supervision de la matrice du CDC section 6 :
     * core_perimetre_supervision n'a volontairement PAS de Policy propre
     * (PerimetreSupervisionPolicy supprimee, jamais atteinte par aucune
     * route). Le sujet reel de l'autorisation est l'utilisateur CIBLE dont
     * on consulte le perimetre, pas une ligne de perimetre.
     */
    public function voirPerimetre(Utilisateur $utilisateur, Utilisateur $cible): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'admin_groupe' => true,
            'dirigeant_groupe' => $utilisateur->getKey() === $cible->getKey(),
            default => false,
        });
    }

    /**
     * ARCHI-L1-ADDENDUM, ADR-L1-12 — porte SEULE, avec voirPerimetre()
     * ci-dessus, l'autorisation de gerer core_perimetre_supervision (voir
     * son docbloc pour la raison de l'absence de Policy dediee).
     */
    public function gererPerimetre(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }

    /**
     * Mission dev-backend (ecran admin_groupe /utilisateurs, 15/10/2026,
     * decision utilisateur explicite, docs/decisions.md) — GET
     * /utilisateurs/indicateurs-groupe (pourcentage de double
     * authentification parmi les roles sensibles, commerciaux sans double
     * authentification, comptes verrouilles). RESERVE A admin_groupe SEUL,
     * MEME RAISONNEMENT QUE FilialePolicy::voirIndicateursGroupe() : la
     * capture de reference n'affiche ces agregats que pour ce role, une
     * extension a dg_filiale resterait a demander explicitement.
     */
    public function voirIndicateursGroupe(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }
}
