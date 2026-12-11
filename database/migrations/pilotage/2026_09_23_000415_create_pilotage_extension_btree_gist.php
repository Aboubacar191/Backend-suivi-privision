<?php

// Historique ADR-L6-02 : sous PostgreSQL cette migration creait l'extension
// btree_gist pour la contrainte d'exclusion ex_jeu_hypotheses_periode_active.
// Sur MySQL 8, RG-P14 est garanti par triggers BEFORE INSERT/UPDATE sur
// pilotage_jeu_hypotheses + controle applicatif. Conservee en no-op.

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void {}

    public function down(): void {}
};
