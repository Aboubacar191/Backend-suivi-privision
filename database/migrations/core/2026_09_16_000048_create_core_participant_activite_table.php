<?php

// ARCHI-L2 § modele_donnees « core_participant_activite » —
// docs/schema-donnees.md lignes 311-312. Nature Commerciale.
//
// filiale_id present malgre le caractere de table de liaison : une table de
// liaison sans filiale_id est une table sans Global Scope, donc une fuite
// possible par jointure (regle 2 de CLAUDE.md).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_participant_activite', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->foreignId('activite_id')->constrained('core_activite');
            $table->foreignId('contact_id')->nullable()->constrained('core_contact');
            $table->foreignId('utilisateur_id')->nullable()->constrained('core_utilisateur');

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('activite_id');
            $table->index('contact_id');
            $table->index('utilisateur_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        // « l'un des deux » (schema ligne 312), donc exactement un, jamais
        // zero ni les deux.
        DB::statement('ALTER TABLE core_participant_activite ADD CONSTRAINT chk_participant_activite_un_seul
                       CHECK ((contact_id IS NOT NULL) <> (utilisateur_id IS NOT NULL))');

        DB::statement('CREATE UNIQUE INDEX uq_participant_contact
                       ON core_participant_activite (activite_id, contact_id)');

        DB::statement('CREATE UNIQUE INDEX uq_participant_utilisateur
                       ON core_participant_activite (activite_id, utilisateur_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('core_participant_activite');
    }
};
