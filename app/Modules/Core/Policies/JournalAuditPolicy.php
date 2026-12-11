<?php

namespace Modules\Core\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * Ecran s35 « Journal d'audit » — AJOUTE le 2026-10-01 (decision utilisateur :
 * « le journal audit est pour les admins »). JournalAuditComponent documentait
 * jusqu'ici l'absence totale de route HTTP, precisement parce qu'exposer
 * core_journal_audit (table TRANSVERSE, sans filiale_id — voir le modele)
 * aux roles mono-filiale de la maquette d'origine (dg_filiale,
 * responsable_commercial) aurait pu laisser filtrer des evenements d'AUTRES
 * filiales (ex. refus_perimetre d'un autre compte). Decision tranchee :
 * reserver l'ecran aux deux roles d'administration introduits/confirmes ce
 * jour (admin_groupe et administrateur_filiale), dont le perimetre couvre
 * exactement ce qu'ils ont le droit de voir (JournalAuditController::index
 * filtre ensuite PAR ACTEUR, pas par un filiale_id qui n'existe pas sur la
 * table).
 *
 * administrateur_filiale est SUPPRIME le 14/10/2026 (decision utilisateur,
 * docs/decisions.md) : ce droit est REPORTE SUR dg_filiale, qui lit
 * desormais le trafic de SA propre filiale — meme semantique, seul le nom
 * du role change.
 */
class JournalAuditPolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe', 'dg_filiale']);
    }
}
