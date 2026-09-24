<?php

namespace Modules\Pilotage\Policies;

use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L7 § structure_des_services_de_L7 (pilotage), ARCHI-L7-ADDENDUM
 * conventions.ce_qui_n_est_PAS_cree — meme patron que
 * Modules\Suivi\Policies\TableauDeBordPolicy : enregistree sur la classe de
 * SERVICE Modules\Pilotage\Services\TableauDeBord.
 *
 * SEULE METHODE LIVREE PAR CETTE MISSION : voirGroupe(), pour
 * GET /pilotage/previsions/groupe (EF-P8.4). voirCommercial(),
 * voirResponsable() et voirDirection() (les trois autres tableaux de bord
 * de pilotage) sont HORS PERIMETRE et n'existent pas ici.
 *
 * dirigeant_groupe SEUL (API-L7 operationId=consulterPrevisionsGroupe) :
 * dg_filiale et admin_groupe compris dans les branches refusees. DEVIENT UNE
 * DEFENSE EN PROFONDEUR NON OBSERVABLE EN HTTP pour la meme raison que cote
 * suivi (Modules\Core\Http\Middleware\ModuleActifSurLePerimetre refuse deja
 * en 404) et RESTE OBLIGATOIRE.
 */
class TableauDeBordPolicy
{
    public function voirGroupe(Utilisateur $utilisateur): bool
    {
        return $utilisateur->hasRole('dirigeant_groupe');
    }
}
