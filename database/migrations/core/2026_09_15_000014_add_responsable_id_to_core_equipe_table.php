<?php

// ARCHI-L1 § modele_donnees « core.equipe » : responsable_id, ajoute une fois
// core.utilisateur cree (000013) — c'est ce qui casse le cycle equipe <->
// utilisateur (conventions.ordre_des_migrations_L1). NULL a la creation :
// une equipe peut exister avant que son responsable soit nomme (EF-1.2).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core.equipe', function (Blueprint $table) {
            $table->foreignId('responsable_id')->nullable()->after('libelle')->constrained('core.utilisateur');
            $table->index('responsable_id');
        });
    }

    public function down(): void
    {
        Schema::table('core.equipe', function (Blueprint $table) {
            $table->dropConstrainedForeignId('responsable_id');
        });
    }
};
