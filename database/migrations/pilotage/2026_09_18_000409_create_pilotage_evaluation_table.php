<?php

// ARCHI-L5 § modele_donnees « pilotage_evaluation » —
// docs/schema-donnees.md lignes 565-567. EF-P4.4, EF-P4.9, EF-P4.3, RG-P07,
// RG-P20. Nature Commerciale.
//
// grille_id NOT NULL : l'evaluation est attachee a la VERSION de grille
// utilisee (EF-P4.3), jamais a « la grille active ». Combine a
// l'immuabilite des versions activees (ADR-L5-03), une evaluation de 2026
// reste interpretable trois versions plus tard.
//
// activite_declenchante_id NULL signifie « saisie spontanee », jamais
// « inconnue ».
//
// AUCUNE SUPPRESSION PHYSIQUE, AUCUNE MODIFICATION (RG-P20) : une
// evaluation erronee se corrige par une NOUVELLE evaluation. Aucun
// SoftDeletes, aucune FK ON DELETE CASCADE/SET NULL vers core_piste ni
// core_activite. AUCUNE FK vers le schema suivi.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pilotage_evaluation', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->foreignId('piste_id')->constrained('core_piste');
            $table->foreignId('grille_id')->constrained('pilotage_grille_scoring');
            $table->foreignId('activite_declenchante_id')->nullable()->constrained('core_activite');
            $table->foreignId('auteur_id')->constrained('core_utilisateur');

            $table->timestampTz('date'); // moment systeme de l'evaluation
            $table->smallInteger('score');
            $table->text('commentaire')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('piste_id');
            $table->index('grille_id');
            $table->index('activite_declenchante_id');
            $table->index('auteur_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement('ALTER TABLE pilotage_evaluation ADD CONSTRAINT chk_evaluation_score
                       CHECK (score BETWEEN 0 AND 100)');

        // « La derniere evaluation de la piste » est l'acces le plus
        // frequent du module (docs/calculs.md § 1), appele pour CHAQUE
        // ligne de la vue pipeline.
        DB::statement('CREATE INDEX ix_evaluation_piste_date
                       ON pilotage_evaluation (piste_id, date DESC)');
    }

    public function down(): void
    {
        Schema::dropIfExists('pilotage_evaluation');
    }
};
