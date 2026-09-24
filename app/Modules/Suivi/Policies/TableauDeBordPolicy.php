<?php

namespace Modules\Suivi\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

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

    /**
     * API-L7 operationId=tableauDeBordCommercialSuivi (EF-12.1) —
     * ARB-L7-09 : ?commercial_id est ici un SUJET, pas un filtre. $sujet est
     * NULLABLE : un compte inexistant et un compte hors perimetre rendent le
     * MEME 403, indiscernables a dessein (le controleur resout le sujet par
     * Utilisateur::query()->find(), jamais findOrFail(), pour ne pas faire
     * de cette route un oracle d'existence de comptes). CETTE GARDE EST
     * L'UNIQUE ECART AU SQUELETTE A UNE INSTRUCTION D'ARCHI-L1-ADDENDUM
     * (return unique, mais precede d'un && plutot que d'un if/else) : aucune
     * des cinq Policies commerciales existantes ne recoit un sujet nullable,
     * ce cas n'a donc pas ete rencontre avant L7.
     */
    public function voirCommercial(Utilisateur $utilisateur, ?Utilisateur $sujet): bool
    {
        return $sujet !== null && RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $sujet->getKey() === $utilisateur->getKey(),
            'responsable_commercial' => $sujet->equipe_id !== null && $sujet->equipe_id === $utilisateur->equipe_id,
            'dg_filiale' => $sujet->filiale_id !== null && $sujet->filiale_id === $utilisateur->filiale_id,
            'dirigeant_groupe' => $sujet->filiale_id !== null && $utilisateur->superviseFiliale($sujet->filiale_id),
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * API-L7 operationId=tableauDeBordEquipeSuivi (EF-12.2) — ?equipe_id est
     * ICI un FILTRE (intersecte avec le perimetre, jamais 403 : une equipe
     * hors perimetre rend un ensemble vide). Cette methode n'AUTORISE QUE LE
     * ROLE ; le retrecissement reel a « son equipe »/« sa filiale »/« son
     * perimetre » est fait par Modules\Suivi\Services\TableauDeBord::equipe().
     */
    public function voirEquipe(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'responsable_commercial', 'dg_filiale', 'dirigeant_groupe' => true,
            'commercial', 'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * API-L7 operationId=consulterIndicateursCommerciaux (EF-12.4, Should).
     * admin_groupe => false : un indicateur de performance commerciale est
     * du contenu commercial (docs/securite-droits.md tient admin_groupe a
     * l'ecart).
     */
    public function voirIndicateurs(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe' => true,
            'admin_groupe' => false,
            default => false,
        });
    }
}
