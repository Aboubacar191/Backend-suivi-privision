<?php

namespace Modules\Pilotage\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Pilotage\Models\JeuHypotheses;

/**
 * ARCHI-L7 § structure_des_services_de_L7 (pilotage), ARCHI-L7-ADDENDUM
 * conventions.ce_qui_n_est_PAS_cree — meme patron que
 * Modules\Suivi\Policies\TableauDeBordPolicy : enregistree sur la classe de
 * SERVICE Modules\Pilotage\Services\TableauDeBord.
 */
class TableauDeBordPolicy
{
    /**
     * API-L7 operationId=consulterPrevisionsGroupe — dirigeant_groupe SEUL.
     * dg_filiale et admin_groupe compris dans les branches refusees. DEVIENT
     * UNE DEFENSE EN PROFONDEUR NON OBSERVABLE EN HTTP (ARCHI-L7-ADDENDUM
     * consequences_acceptees) : Modules\Core\Http\Middleware\
     * ModuleActifSurLePerimetre refuse deja en 404, AVANT la Policy, tout
     * appelant dont perimetreDeSupervision() est vide.
     */
    public function voirGroupe(Utilisateur $utilisateur): bool
    {
        return $utilisateur->hasRole('dirigeant_groupe');
    }

    /**
     * API-L7 operationId=tableauDeBordCommercialPilotage (EF-P8.1) —
     * ARB-L7-09 : ?commercial_id est ici un SUJET, pas un filtre. $sujet
     * NULLABLE, meme raison que Modules\Suivi\Policies\TableauDeBordPolicy::
     * voirCommercial() : un compte inexistant et un compte hors perimetre
     * d'encadrement rendent le MEME 403.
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
     * API-L7 operationId=tableauDeBordResponsablePilotage (EF-P8.2) —
     * UN COMMERCIAL N'Y A PAS ACCES : branche 'commercial' => false
     * (l'ecran d'un commercial est /pilotage/tableaux-de-bord/commercial).
     * ?equipe_id et ?commercial_id sont ici des FILTRES : intersectes avec
     * le perimetre, jamais 403.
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
     * API-L7 operationId=tableauDeBordDirectionPilotage (EF-P8.3) —
     * dg_filiale ET dirigeant_groupe SEULS. LE REFUS AU
     * responsable_commercial EST DELIBERE (API-L7) : son ecran est
     * /pilotage/tableaux-de-bord/responsable, et un objectif de filiale
     * n'est pas une donnee d'equipe.
     */
    public function voirDirection(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'dg_filiale', 'dirigeant_groupe' => true,
            'commercial', 'responsable_commercial', 'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * API-L7 operationId=consulterEvolutionMensuelle (EF-P8.5) — MEME
     * PATRON QUE Modules\Pilotage\Policies\JeuHypothesesPolicy::view() : le
     * JEU EST RESOLU AVANT la Policy (Modules\Pilotage\Http\Controllers\
     * Concerns\ResoutJeuHypotheses) et charge par anticipation avec
     * 'repartitionCommercial' — cette methode N'EMET AUCUNE REQUETE.
     * admin_groupe => false : une previsionnelle est du contenu commercial.
     */
    public function voirEvolution(Utilisateur $utilisateur, JeuHypotheses $jeu): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $jeu->repartitionCommercial->contains(fn ($ligne): bool => $ligne->utilisateur_id === $utilisateur->getKey()),
            'responsable_commercial' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $jeu->filiale_id,
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $jeu->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($jeu->filiale_id),
            'admin_groupe' => false,
            default => false,
        });
    }
}
