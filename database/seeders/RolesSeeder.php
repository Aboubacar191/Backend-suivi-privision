<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

/**
 * RGL1-01 et la matrice des droits du CDC § 6 — les roles de l'application.
 * Semes ici et JAMAIS ecrits en dur ailleurs (ARCHI-L1 conventions.seeders).
 *
 * administrateur_filiale AJOUTE le 2026-10-01 (decision utilisateur, hors
 * matrice d'origine du CDC), puis ETENDU le 13/10/2026 (creation/modification
 * de comptes de sa filiale), a ete SUPPRIME le 14/10/2026 (decision
 * utilisateur directe, docs/decisions.md) : un seul compte le portait en
 * base (id=8, aucun autre role cumule), reattribue a dg_filiale par la
 * commande Modules\Core\Console\Commands\
 * ReattribuerAdministrateurFilialeVersDgFiliale AVANT ce retrait. TOUTES les
 * capacites qu'il portait (gererParametres sur core_parametre_filiale,
 * CRUD de suivi_texte_type et de suivi_modele_devis, lecture du journal
 * d'audit de sa filiale, creation/modification bornee de comptes) sont
 * REPORTEES SUR dg_filiale — voir FilialePolicy, TexteTypePolicy,
 * JournalAuditPolicy, UtilisateurPolicy et ServiceCompteUtilisateur, qui
 * portent desormais ces regles sous ce role. Ne JAMAIS reintroduire ce nom
 * de role sans nouvelle decision utilisateur explicite.
 *
 * guard_name non precise : spatie retombe sur config('auth.defaults.guard')
 * ('web'), guard dont le provider 'users' pointe vers
 * Modules\Core\Models\Utilisateur (config/auth.php, ADR-L1-01). La
 * resolution de guard de HasRoles se fait par la classe du modele, pas par
 * le garde qui a authentifie la requete : elle reste donc valide pour les
 * requetes authentifiees via auth:sanctum.
 */
class RolesSeeder extends Seeder
{
    /**
     * @var list<string>
     */
    private const ROLES = [
        'admin_groupe',
        'dirigeant_groupe',
        'dg_filiale',
        'responsable_commercial',
        'commercial',
    ];

    public function run(): void
    {
        foreach (self::ROLES as $role) {
            Role::query()->firstOrCreate(['name' => $role]);
        }
    }
}
