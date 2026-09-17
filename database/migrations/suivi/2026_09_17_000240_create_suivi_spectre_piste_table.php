<?php

// ARCHI-L3 § modele_donnees « suivi.spectre_piste » —
// docs/schema-donnees.md lignes 494-496. Spectre DE LA PISTE, copie du tiers
// a la creation, ajustable sans impact sur le tiers (RG-08). Nature
// Commerciale. Table LUE a chaque calcul de couverture (RG-09).
//
// AUCUNE FK vers suivi.spectre_decision (RG-08) : la ligne copiee ne sait pas
// de quelle ligne source elle vient. AUCUNE FK vers le schema pilotage.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suivi.spectre_piste', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->foreignId('piste_id')->constrained('core.piste');
            $table->foreignId('fonction_decisionnelle_id')->constrained('core.fonction_decisionnelle');
            $table->foreignId('contact_id')->nullable()->constrained('core.contact');

            $table->smallInteger('poids'); // RG-07 : 0..4

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('piste_id');
            $table->index('fonction_decisionnelle_id');
            $table->index('contact_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement('ALTER TABLE suivi.spectre_piste ADD CONSTRAINT chk_spectre_piste_poids
                       CHECK (poids BETWEEN 0 AND 4)');

        // Rend la copie RG-08 idempotente : un rejeu ne double aucun poids.
        DB::statement('CREATE UNIQUE INDEX uq_spectre_piste_contact
                       ON suivi.spectre_piste (piste_id, contact_id)
                       WHERE contact_id IS NOT NULL');

        DB::statement('CREATE UNIQUE INDEX uq_spectre_piste_fonction_anonyme
                       ON suivi.spectre_piste (piste_id, fonction_decisionnelle_id)
                       WHERE contact_id IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('suivi.spectre_piste');
    }
};
