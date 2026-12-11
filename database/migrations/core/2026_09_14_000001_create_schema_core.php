<?php

// Historique ADR-L0-08 : sous PostgreSQL cette migration creait le schema
// `core`. Le projet est porte sur MySQL : UNE SEULE base, tables prefixees
// (core_*, suivi_*, pilotage_*). Il n'y a plus de schema a creer ; la
// migration est conservee en no-op pour garder l'historique et l'ordre.
//
// Plage de numerotation reservee au module core : 000001-000199.

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // no-op (MySQL : pas de schema distinct).
    }

    public function down(): void
    {
        // no-op : le rollback des tables est porte par chaque migration.
    }
};
