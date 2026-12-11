<?php

namespace Tests\Support;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * ARCHI-L1-ADDENDUM § standards.forme_imposee_des_policies_commerciales,
 * ADR-L1-11 point (8) — Policy TEMOIN, jamais utilisee en dehors des tests,
 * sur une ressource commerciale FICTIVE (aucun modele commercial n'existe
 * avant L2). Reproduit le SQUELETTE IMPOSE a la lettre :
 *   - 'admin_groupe' => false DANS le match (une branche, pas un return
 *     anticipe) : absence d'octroi, element neutre de l'union, ne casse
 *     jamais le cumul admin_groupe + dirigeant_groupe ;
 *   - 'dirigeant_groupe' => $u->superviseFiliale(...), qui ne consulte QUE
 *     core_perimetre_supervision (perimetreDeSupervision()) — JAMAIS
 *     filialesAutorisees(), qui est l'ensemble UNI entre tous les roles et
 *     dont la lecture depuis cette branche etait la cause exacte de CA-19
 *     (invariant de non-contamination).
 */
class PolicyTemoinCommerciale
{
    public function view(Utilisateur $utilisateur, int $filialeRessource): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale' => $utilisateur->filiale_id === $filialeRessource,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($filialeRessource),
            'admin_groupe' => false,
            default => false,
        });
    }
}
