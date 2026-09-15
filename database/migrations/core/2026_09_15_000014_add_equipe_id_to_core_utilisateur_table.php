<?php

// ARCHI-L1 § modele_donnees « core.utilisateur » : equipe_id, colonne de la
// derivation d'equipe (ADR-L0-11). Le cycle utilisateur <-> equipe se casse
// par cet ALTER, jamais par une FK differee (ARCHI-L1 conventions.migrations).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core.utilisateur', function (Blueprint $table) {
            $table->foreignId('equipe_id')->nullable()->after('filiale_id')->constrained('core.equipe');
            $table->index('equipe_id');
        });
    }

    public function down(): void
    {
        Schema::table('core.utilisateur', function (Blueprint $table) {
            $table->dropConstrainedForeignId('equipe_id');
        });
    }
};
