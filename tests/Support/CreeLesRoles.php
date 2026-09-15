<?php

namespace Tests\Support;

use Spatie\Permission\Models\Role;

/**
 * ARCHI-L1 § conventions.seeders — les cinq roles spatie de la matrice du
 * CDC § 6. guard_name 'web' : c'est le seul guard dont le provider pointe
 * vers Modules\Core\Models\Utilisateur dans config/auth.php (le garde
 * 'sanctum' est enregistre par le paquet SANS provider — ADR-L1-01
 * consequence (2) — donc Spatie\Permission\Guard::getDefaultName() retombe
 * sur config('auth.defaults.guard') = 'web').
 */
trait CreeLesRoles
{
    /** @var list<string> */
    protected array $roles = [
        'commercial',
        'responsable_commercial',
        'dg_filiale',
        'dirigeant_groupe',
        'admin_groupe',
    ];

    protected function creeLesRoles(): void
    {
        foreach ($this->roles as $role) {
            Role::findOrCreate($role, 'web');
        }
    }
}
