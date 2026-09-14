<?php

// ADR-L0-08 — chaque schema PostgreSQL est cree par la PREMIERE migration de
// son propre module. Une installation CRM Groupe seul (core + suivi) ne
// charge jamais ce fichier : le schema pilotage n'existe alors pas en base
// (docs/architecture.md § « Modes de deploiement »).
//
// Plage de numerotation reservee au module pilotage : 000400-000599
// (docs/schema-donnees.md § « Creation des schemas PostgreSQL »). Doit
// s'executer avant 2026_09_14_000410_create_pilotage_entree_pipeline_table.php.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SCHEMA IF NOT EXISTS pilotage');
    }

    public function down(): void
    {
        // ADR-L0-08 : un DROP SCHEMA CASCADE detruit toutes les donnees du
        // module. Rollback reserve au developpement, jamais a la production.
        DB::statement('DROP SCHEMA IF EXISTS pilotage CASCADE');
    }
};
