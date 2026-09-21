<?php

// ARCHI-L5 § modele_donnees « pilotage.option_critere » —
// docs/schema-donnees.md lignes 555-556. EF-P4.1, RG-P06. Nature
// Commerciale.
//
// points borne de LIGNE seulement (0..100) : la somme vaut 100 (RG-P06) est
// une contrainte d'AGREGAT sur trois tables, portee par
// Pilotage\Services\ActivationGrille (ADR-L5-04, mission separee), jamais
// un CHECK.
//
// AUCUNE FK vers le schema suivi.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pilotage.option_critere', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->foreignId('critere_id')->constrained('pilotage.critere_scoring');

            $table->string('libelle', 120);
            $table->smallInteger('points');
            $table->smallInteger('ordre');

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('critere_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement('ALTER TABLE pilotage.option_critere ADD CONSTRAINT chk_option_critere_libelle
                       CHECK (btrim(libelle) <> \'\')');

        DB::statement('ALTER TABLE pilotage.option_critere ADD CONSTRAINT chk_option_critere_points
                       CHECK (points BETWEEN 0 AND 100)');

        DB::statement('CREATE UNIQUE INDEX uq_option_critere_ordre
                       ON pilotage.option_critere (critere_id, ordre)');
    }

    public function down(): void
    {
        Schema::dropIfExists('pilotage.option_critere');
    }
};
