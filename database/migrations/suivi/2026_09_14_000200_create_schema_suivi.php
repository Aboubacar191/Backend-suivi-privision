<?php

// ADR-L0-08 — chaque schema PostgreSQL est cree par la PREMIERE migration de
// son propre module. Une installation Pilocom seul (core + pilotage) ne
// charge jamais ce fichier : le schema suivi n'existe alors pas en base
// (docs/architecture.md § « Modes de deploiement »).
//
// Plage de numerotation reservee au module suivi : 000200-000399
// (docs/schema-donnees.md § « Creation des schemas PostgreSQL »).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SCHEMA IF NOT EXISTS suivi');
    }

    public function down(): void
    {
        // ADR-L0-08 : un DROP SCHEMA CASCADE detruit toutes les donnees du
        // module. Rollback reserve au developpement, jamais a la production.
        DB::statement('DROP SCHEMA IF EXISTS suivi CASCADE');
    }
};
