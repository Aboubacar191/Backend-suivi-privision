<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * ADR-L1-01 — App\Models\User n'existe plus, ce seeder par defaut du
 * squelette Laravel ne le reference plus. RGL1-01 : seme les cinq roles de
 * l'application (RolesSeeder), jamais en dur.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RolesSeeder::class);
    }
}
