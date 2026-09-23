<?php

namespace Modules\Pilotage\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Pilotage\Models\JeuHypotheses;

/**
 * ADR-L6-09 — UNE SEULE POLICY pour L6 : la cascade et le suivi de periode
 * sont autorises PAR DELEGATION au jeu parent (view()), que le controleur
 * resout et charge AVANT toute lecture (mission HTTP separee, API-L6). Ni
 * CascadeCalculeePolicy, ni SuiviPeriodePolicy : elles ne seraient atteintes
 * par aucune route (BUG-L1-16).
 *
 * SQUELETTE IMPOSE, RECOPIE SANS AMENAGEMENT (ARCHI-L1-ADDENDUM
 * standards.forme_imposee_des_policies_commerciales) : une seule instruction
 * return RolesCumules::unAuMoins(...) par methode publique, aucun flot de
 * controle, aucun appel a la methode d'ensemble de structure de
 * l'utilisateur, aucune lecture de $u->role.
 *
 * CINQ METHODES, ET PAS UNE DE PLUS : view, create, update, soumettre,
 * valider. AUCUNE methode delete ni supprimer (RG-P20).
 *
 * DEUX MECANISMES, JAMAIS UN SEUL (ARCHI-L1-ADDENDUM) : create/update/
 * soumettre/valider PORTENT SUR LA FICHE, chargee par anticipation — cette
 * Policy N'EMET AUCUNE REQUETE : le droit d'un commercial sur un jeu derive
 * de sa presence dans repartition_commercial, CHARGEE PAR ANTICIPATION avec
 * le jeu (le controleur eager-charge cette relation ; ->repartitionCommercial
 * lit ici la collection deja en memoire, jamais un nouveau Builder).
 *
 * CAS NOMME (ADR-L6-09) : quand la repartition par commercial est ABSENTE
 * (EF-P6.4 est Should), AUCUN commercial ne voit le jeu — lecture stricte de
 * « les siens » : sans part attribuee, rien n'est sien.
 */
final class JeuHypothesesPolicy
{
    /**
     * EF-P6.1 — matrice CDC Pilocom § 9, ligne « Hypotheses et objectifs » :
     * commercial L (les siens), responsable C L M, DG filiale L V,
     * dirigeant groupe L (perim.), admin groupe tiret.
     */
    public function view(Utilisateur $utilisateur, JeuHypotheses $jeu): bool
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

    /**
     * EF-P6.1 — 'responsable_commercial' SEUL : le CDC donne « C L M » au
     * responsable et « L V » au DG filiale — LE DIRECTEUR GENERAL NE REDIGE
     * PAS, il valide (valider()). Aucun objet n'existe encore : le
     * cloisonnement par filiale du jeu CREE relevera du contexte de
     * filiale, verifie par le Global Scope a l'ecriture.
     */
    public function create(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'responsable_commercial' => true,
            default => false,
        });
    }

    /**
     * EF-P6.1, ADR-L6-04 — 'responsable_commercial' SEUL, sur SA filiale.
     */
    public function update(Utilisateur $utilisateur, JeuHypotheses $jeu): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'responsable_commercial' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $jeu->filiale_id,
            default => false,
        });
    }

    /**
     * EF-P6.5 — brouillon -> en_validation, 'responsable_commercial' SEUL.
     */
    public function soumettre(Utilisateur $utilisateur, JeuHypotheses $jeu): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'responsable_commercial' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $jeu->filiale_id,
            default => false,
        });
    }

    /**
     * RG-P14 (« son activation suppose la validation du directeur general »)
     * — 'dg_filiale' SEUL : aucune branche 'responsable_commercial', aucune
     * branche 'dirigeant_groupe' (RG-P01, RG-06 : lecture seule).
     */
    public function valider(Utilisateur $utilisateur, JeuHypotheses $jeu): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $jeu->filiale_id,
            default => false,
        });
    }
}
