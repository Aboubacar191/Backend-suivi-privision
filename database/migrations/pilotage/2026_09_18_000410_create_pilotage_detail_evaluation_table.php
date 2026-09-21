<?php

// ARCHI-L5 § modele_donnees « pilotage.detail_evaluation » —
// docs/schema-donnees.md ligne 569. EF-P4.4 : une option retenue par
// critere, et les points correspondants. Nature Commerciale.
//
// points est une COPIE des points de l'option au moment de l'evaluation
// (second filet, redondant avec option_critere.points tant que la version
// de grille est immuable).
//
// AUCUNE CONTRAINTE DE BASE ne verifie que critere_id/option_id
// appartiennent a la grille de l'evaluation : contrainte de CHEMIN, portee
// par Pilotage\Services\Evaluation (mission separee), SANS FILET EN BASE.
//
// AUCUNE SUPPRESSION PHYSIQUE (RG-P20, le detail suit son evaluation).
// AUCUNE FK vers le schema suivi.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pilotage.detail_evaluation', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->foreignId('evaluation_id')->constrained('pilotage.evaluation');
            $table->foreignId('critere_id')->constrained('pilotage.critere_scoring');
            $table->foreignId('option_id')->constrained('pilotage.option_critere');

            $table->smallInteger('points');

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('evaluation_id');
            $table->index('critere_id');
            $table->index('option_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement('ALTER TABLE pilotage.detail_evaluation ADD CONSTRAINT chk_detail_evaluation_points
                       CHECK (points BETWEEN 0 AND 100)');

        // Une seule option par critere (EF-P4.4) : deux lignes sur le meme
        // critere font un score superieur a 100 sans qu'aucune erreur
        // n'apparaisse.
        DB::statement('CREATE UNIQUE INDEX uq_detail_evaluation_critere
                       ON pilotage.detail_evaluation (evaluation_id, critere_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('pilotage.detail_evaluation');
    }
};
