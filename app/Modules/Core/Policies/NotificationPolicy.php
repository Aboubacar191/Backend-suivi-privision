<?php

namespace Modules\Core\Policies;

use Modules\Core\Models\Notification;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L7 § standards.forme_imposee_des_policies_commerciales.
 * la_policy_de_notification_est_l_exception_qui_confirme — NotificationPolicy
 * N'EST PAS UNE POLICY COMMERCIALE et NE SUIT DONC PAS le squelette
 * RolesCumules::unAuMoins(...). Le droit de lire/marquer une notification ne
 * depend d'AUCUN role : il depend d'UNE SEULE CHOSE, etre son destinataire.
 * AUCUN role n'y deroge, ni dg_filiale, ni dirigeant_groupe, ni admin_groupe
 * — personne ne lit les notifications d'autrui. Decision de confidentialite,
 * pas un oubli (API-L7 invariant 2) : un 403 revelerait qu'une notification
 * de cet identifiant existe et appartient a quelqu'un d'autre. LA RECHERCHE
 * DU MODELE S'EXECUTE SOUS LE SCOPE DE VISIBILITE (Notification::
 * visiblesPar()) ET SOUS LE GLOBAL SCOPE DE FILIALE, DONC AVANT CETTE
 * POLICY : en pratique elle N'EST JAMAIS ATTEINTE en echec sur
 * POST /notifications/{id}/lu (le controleur charge deja SOUS le scope de
 * visibilite), mais elle reste OBLIGATOIRE (endpoints_de_L7_sans_policy = 0)
 * et sert de DEFENSE EN PROFONDEUR.
 */
class NotificationPolicy
{
    public function voir(Utilisateur $utilisateur, Notification $notification): bool
    {
        return $notification->destinataire_id === $utilisateur->getKey();
    }

    /**
     * GET /notifications, GET /notifications/compteur, POST /notifications/
     * lues (CLAUDE.md § 3 : chaque endpoint passe par une Policy,
     * seuils_qualite.endpoints_de_L7_sans_policy = 0). AUCUNE DEPENDANCE A
     * UN ROLE, pour la meme raison que voir() : les notifications existent
     * dans les trois modes de deploiement, pour les cinq roles — le
     * cloisonnement REEL est le scope de visibilite (destinataire_id), pas
     * un role. UN admin_groupe AUTORISE ICI NE VOIT RIEN DE PLUS : il n'est
     * destinataire d'AUCUN des quatorze types (seuil
     * destinataires_admin_groupe = 0), donc une liste, un compteur ou un
     * marquage en masse lui rendent tous un ensemble vide, jamais une fuite.
     */
    public function voirLesSiennes(Utilisateur $utilisateur): bool
    {
        return true;
    }
}
