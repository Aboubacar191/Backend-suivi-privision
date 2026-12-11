<?php

// ARCHI-L1 § conventions.ordre_des_migrations_L1, etape 000015 : ajout des FK
// created_by/updated_by la ou elles s'appliquent, une fois core_utilisateur
// cree (000013). Concerne core_equipe (reference core_utilisateur) et
// core_utilisateur lui-meme (auto-reference : le premier administrateur n'a
// pas de createur, d'ou le NULL).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core_equipe', function (Blueprint $table) {
            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');
            $table->index('created_by');
            $table->index('updated_by');
        });

        Schema::table('core_utilisateur', function (Blueprint $table) {
            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');
            $table->index('created_by');
            $table->index('updated_by');
        });
    }

    public function down(): void
    {
        Schema::table('core_utilisateur', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
            $table->dropConstrainedForeignId('updated_by');
        });

        Schema::table('core_equipe', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
            $table->dropConstrainedForeignId('updated_by');
        });
    }
};
