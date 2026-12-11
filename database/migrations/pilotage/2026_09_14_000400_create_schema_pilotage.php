<?php

// Historique ADR-L0-08 : sous PostgreSQL cette migration creait le schema
// `pilotage`. Porte sur MySQL : UNE SEULE base, tables prefixees (`pilotage_*`).
// Conservee en no-op pour garder l'historique et l'ordre.

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void {}

    public function down(): void {}
};
