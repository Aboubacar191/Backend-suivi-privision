<?php

namespace Tests\Support;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * ARCHI-L1 § filtres_cumules.filtre_2_perimetre.coexistence_admin_groupe
 * .ce_qui_est_testable_en_L1 — Policy TEMOIN, jamais utilisee en dehors des
 * tests, sur une ressource commerciale FICTIVE (aucun modele commercial
 * n'existe avant L2). Elle reproduit fidelement la regle imposee : la
 * branche admin_groupe rend TOUJOURS false (absence d'octroi), sans jamais
 * s'ecrire `if (RolesCumules::unRoleParmi($u, ['admin_groupe'])) return
 * false;` en tete de methode — cela transformerait une absence d'octroi en
 * interdiction et casserait le cas de cumul admin_groupe + dirigeant_groupe
 * (conventions.roles_cumules). Les droits s'UNISSENT : c'est la branche
 * dirigeant_groupe, evaluee independamment, qui accorde l'acces au titre du
 * second role porte.
 */
class PolicyTemoinCommerciale
{
    public function view(Utilisateur $utilisateur, int $filialeRessource): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale' => $utilisateur->filiale_id === $filialeRessource,
            'dirigeant_groupe' => in_array($filialeRessource, $utilisateur->filialesAutorisees(), true),
            default => false,
        });
    }
}
