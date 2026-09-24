<?php

namespace Modules\Suivi\Policies;

use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L7 § structure_des_services_de_L7 (suivi), ARCHI-L7-ADDENDUM
 * conventions.ce_qui_n_est_PAS_cree — enregistree sur la classe de SERVICE
 * Modules\Suivi\Services\TableauDeBord (Gate::policy(), meme patron que
 * Modules\Suivi\Policies\ChargePortefeuillePolicy) : aucune ligne unique a
 * autoriser sur une vue agregee, aucun modele Eloquent invente pour ce seul
 * besoin.
 *
 * SEULE METHODE LIVREE PAR CETTE MISSION : voirGroupe(), pour
 * GET /suivi/tableaux-de-bord/groupe (EF-12.3). Les methodes voirCommercial()
 * et voirEquipe() (EF-12.1, EF-12.2) sont HORS PERIMETRE (onze autres
 * operations de L7, tranches suivantes) et n'existent pas ici.
 *
 * dirigeant_groupe SEUL (API-L7 operationId=tableauDeBordGroupeSuivi) :
 * toutes les autres branches valent false, ADMIN_GROUPE COMPRIS — ce n'est
 * PAS une lacune, c'est le droit du CDC section 6 (ADR-L1-11, absence
 * d'octroi). CETTE POLICY DEVIENT UNE DEFENSE EN PROFONDEUR NON OBSERVABLE
 * EN HTTP (ADR-L7-11 consequences_acceptees) : Modules\Core\Http\Middleware\
 * ModuleActifSurLePerimetre refuse deja en 404, AVANT la Policy, tout
 * appelant dont perimetreDeSupervision() est vide, c'est-a-dire tout
 * appelant qui n'est pas dirigeant_groupe. ELLE RESTE OBLIGATOIRE
 * (endpoints_de_L7_sans_policy = 0) et n'est PAS retiree au motif qu'elle
 * serait « morte ».
 */
class TableauDeBordPolicy
{
    public function voirGroupe(Utilisateur $utilisateur): bool
    {
        return $utilisateur->hasRole('dirigeant_groupe');
    }
}
