<?php

namespace Modules\Core\Contracts;

use Modules\Core\Services\DemandeNotification;

/**
 * ARCHI-L7 § ADR-L7-01, conventions.structure_des_services_de_L7.core --
 * C'EST TOUT CE QUE Suivi ET Pilotage CONNAISSENT DE LA NOTIFICATION. Une
 * seule methode, aucun retour, aucune exception propagee : le mecanisme de
 * non-blocage (ADR-L7-08) vit entierement dans l'unique implementation,
 * Modules\Core\Services\EmissionNotification, liee dans
 * Modules\Core\CoreServiceProvider.
 *
 * Un module qui injecte CETTE interface NE NOMME AUCUNE TABLE de core :
 * c'est ce qui maintient a zero, sans amenagement, les seuils
 * ecritures_de_suivi_dans_une_table_core et
 * ecritures_de_pilotage_dans_une_table_core (meme mecanisme qu'ADR-L6-08
 * pour Modules\Core\Contracts\ResolveurParametreFiliale et
 * core_parametre_filiale).
 */
interface EmetteurNotification
{
    /**
     * N'ECHOUE JAMAIS DU POINT DE VUE DE L'APPELANT : une notification ne
     * fait jamais echouer l'acte metier qui la declenche (ADR-L7-08). Toute
     * defaillance (contrainte violee, base indisponible, file en panne) est
     * interceptee et journalisee par l'implementation, jamais propagee ici.
     */
    public function emettre(DemandeNotification $demande): void;
}
