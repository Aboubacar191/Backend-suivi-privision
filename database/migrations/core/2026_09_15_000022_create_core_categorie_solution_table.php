<?php

// ARCHI-L1 § modele_donnees « core_categorie_solution ». Referentiel de
// filiale (EF-2.4). Cible de core_piste_categorie_solution (lot L2). Vit dans
// core et non dans suivi : pilotage doit la lire pour EF-P2.3 et ne
// referencera jamais suivi (RGL0-04). AUCUNE suppression physique (RG-18,
// CA-24).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_categorie_solution', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->string('libelle', 100);
            $table->smallInteger('ordre')->default(0);
            $table->boolean('actif')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('created_by');
            $table->index('updated_by');
            $table->index('actif');
            $table->index(['filiale_id', 'ordre']);
        });

        DB::statement('CREATE UNIQUE INDEX uq_categorie_solution_filiale_libelle
                       ON core_categorie_solution (filiale_id, (lower(libelle)))');
    }

    public function down(): void
    {
        Schema::dropIfExists('core_categorie_solution');
    }
};
