<?php

// ARCHI-L6 § modele_donnees « pilotage_repartition_mensuelle » —
// docs/schema-donnees.md ligne 588-589. EF-P6.3. Nature Commerciale.
//
// UN MOIS EST LE PREMIER JOUR DU MOIS (standards.format_date), jamais un
// couple (annee, mois) ni une chaine 'YYYY-MM'.
//
// LA BORNE BASSE DE poids EST ZERO INCLUS, contrairement a
// hypothese_ligne.part : un mois de fermeture ou de treve des affaires
// porte legitimement un poids nul, et le retirer de la liste rendrait la
// periode trouee. Dissymetrie assumee (ARCHI-L6).
//
// SOMME DES POIDS = 1,0000 : contrainte d'AGREGAT, portee par
// Pilotage\Services\AgregatJeuHypotheses (mission separee), verifiee en
// DIX-MILLIEMES ENTIERS. REPARTITION UNIFORME PAR DEFAUT (EF-P6.3),
// algorithme impose au niveau service (ARCHI-L6).
//
// GEL (ADR-L6-05) : trigger trg_repartition_mensuelle_gel, pose par la
// migration 2026_09_23_000423, en fin de plage.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pilotage_repartition_mensuelle', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filiale_id')->constrained('core_filiale');

            $table->foreignId('jeu_id')->constrained('pilotage_jeu_hypotheses');

            $table->date('mois');
            $table->decimal('poids', 5, 4);

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('jeu_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement('CREATE UNIQUE INDEX uq_repartition_mensuelle ON pilotage_repartition_mensuelle (jeu_id, mois)');

        DB::statement('ALTER TABLE pilotage_repartition_mensuelle ADD CONSTRAINT chk_repartition_mensuelle_mois
                       CHECK (EXTRACT(DAY FROM mois) = 1)');

        DB::statement('ALTER TABLE pilotage_repartition_mensuelle ADD CONSTRAINT chk_repartition_mensuelle_poids
                       CHECK (poids >= 0 AND poids <= 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('pilotage_repartition_mensuelle');
    }
};
