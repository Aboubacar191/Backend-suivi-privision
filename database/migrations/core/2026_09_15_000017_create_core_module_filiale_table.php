<?php

// ARCHI-L1 § modele_donnees « core.module_filiale ». Table lue a CHAQUE
// requete portant sur une route de module (CA-18, RGL1-02). 'core' n'y
// figure pas : core est toujours actif, une ligne core serait un etat qui ne
// peut pas exister. L'absence de ligne et actif=false valent la meme chose :
// module inactif, donc 404.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.module_filiale', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->string('module', 20);
            $table->boolean('actif')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            // Sert d'index de lecture du middleware module:.
            $table->unique(['filiale_id', 'module']);
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement("ALTER TABLE core.module_filiale ADD CONSTRAINT chk_module_filiale_module
                       CHECK (module IN ('suivi', 'pilotage'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('core.module_filiale');
    }
};
