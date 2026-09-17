<?php

// ARCHI-L3 § modele_donnees « suivi.spectre_decision » —
// docs/schema-donnees.md lignes 491-492. Spectre de decision DU TIERS — le
// modele de reference, copie vers la piste sans impact reciproque (RG-08).
// Nature Commerciale.
//
// contact_id NULL AUTORISE : une fonction decisionnelle peut etre identifiee
// sans que la personne le soit. Consequence portee par le SERVICE (RG-09,
// mission separee) : une ligne sans contact_id ne compte jamais au
// numerateur de la couverture, seulement au denominateur.
//
// AUCUNE FK vers suivi.spectre_piste (copie de VALEURS, pas de reference) ni
// vers le schema pilotage : pilotage recoit la couverture par l'evenement
// SpectreMisAJour, jamais en lisant cette table.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suivi.spectre_decision', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->foreignId('tiers_id')->constrained('core.tiers');
            $table->foreignId('fonction_decisionnelle_id')->constrained('core.fonction_decisionnelle');
            $table->foreignId('contact_id')->nullable()->constrained('core.contact');

            $table->smallInteger('poids'); // RG-07 : 0..4

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('tiers_id');
            $table->index('fonction_decisionnelle_id');
            $table->index('contact_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement('ALTER TABLE suivi.spectre_decision ADD CONSTRAINT chk_spectre_decision_poids
                       CHECK (poids BETWEEN 0 AND 4)');

        // Un meme contact ne figure qu'une fois dans le spectre d'un tiers.
        DB::statement('CREATE UNIQUE INDEX uq_spectre_decision_contact
                       ON suivi.spectre_decision (tiers_id, contact_id)
                       WHERE contact_id IS NOT NULL');

        // Une seule ligne anonyme par fonction. Aucune unicite sur
        // (tiers_id, fonction_decisionnelle_id) au cas general : deux
        // personnes peuvent porter la meme fonction decisionnelle.
        DB::statement('CREATE UNIQUE INDEX uq_spectre_decision_fonction_anonyme
                       ON suivi.spectre_decision (tiers_id, fonction_decisionnelle_id)
                       WHERE contact_id IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('suivi.spectre_decision');
    }
};
