<?php

// ADR-L0-08 — chaque schema PostgreSQL est cree par la PREMIERE migration de
// son propre module, jamais par un script d'initialisation Docker : une
// installation « Pilocom seul » ou « CRM seul » ne doit embarquer que les
// schemas de ses modules actifs (docs/architecture.md).
//
// Plage de numerotation reservee au module core : 000001-000199
// (docs/schema-donnees.md § « Creation des schemas PostgreSQL »).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SCHEMA IF NOT EXISTS core');
    }

    public function down(): void
    {
        // ADR-L0-08 : un DROP SCHEMA CASCADE detruit toutes les donnees du
        // module. Rollback reserve au developpement, jamais a la production.
        DB::statement('DROP SCHEMA IF EXISTS core CASCADE');
    }
};
