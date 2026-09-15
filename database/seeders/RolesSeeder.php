<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

/**
 * RGL1-01 et la matrice des droits du CDC § 6 — les cinq roles de
 * l'application. Semes ici et JAMAIS ecrits en dur ailleurs
 * (ARCHI-L1 conventions.seeders).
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
