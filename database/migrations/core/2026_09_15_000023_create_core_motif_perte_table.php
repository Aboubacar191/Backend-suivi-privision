<?php

// ARCHI-L1 § modele_donnees « core.motif_perte ». Referentiel de filiale
// (EF-2.3). Memes contraintes que core.origine_contact. AUCUNE suppression
// physique (RG-18, CA-24).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.motif_perte', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->string('libelle', 100);
            $table->smallInteger('ordre')->default(0);
            $table->boolean('actif')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('created_by');
            $table->index('updated_by');
            $table->index('actif');
            $table->index(['filiale_id', 'ordre']);
        });

        DB::statement('CREATE UNIQUE INDEX uq_motif_perte_filiale_libelle
                       ON core.motif_perte (filiale_id, lower(libelle))');
    }

    public function down(): void
    {
        Schema::dropIfExists('core.motif_perte');
    }
};
