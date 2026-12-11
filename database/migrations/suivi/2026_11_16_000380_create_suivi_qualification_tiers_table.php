<?php

// Decision LLM Council D3 (16/11/2026) — suivi_qualification_tiers.
// Table satellite 1:1 de qualification financiere / actionnariale Grands
// Comptes rattachee a core_tiers, isolee dans le module suivi pour ne pas
// polluer core_tiers avec des colonnes nullables a 95 %. Montant
// capital_social en entier bigint FCFA (CLAUDE.md regle 6).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suivi_qualification_tiers', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->foreignId('tiers_id')->constrained('core_tiers');

            $table->string('groupe_appartenance', 150)->nullable();
            $table->string('forme_juridique', 80)->nullable();
            $table->bigInteger('capital_social')->nullable();
            $table->decimal('part_actionnariat_prive', 5, 2)->nullable();
            $table->decimal('part_actionnariat_public', 5, 2)->nullable();
            $table->integer('nombre_filiales')->nullable();
            $table->integer('nombre_agences')->nullable();
            $table->date('date_creation_entreprise')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->unique('tiers_id', 'uq_qualification_tiers_tiers');
            $table->index('filiale_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement('ALTER TABLE suivi_qualification_tiers ADD CONSTRAINT chk_qualif_tiers_capital CHECK (capital_social IS NULL OR capital_social >= 0)');
        DB::statement('ALTER TABLE suivi_qualification_tiers ADD CONSTRAINT chk_qualif_tiers_act_prive CHECK (part_actionnariat_prive IS NULL OR (part_actionnariat_prive >= 0 AND part_actionnariat_prive <= 100))');
        DB::statement('ALTER TABLE suivi_qualification_tiers ADD CONSTRAINT chk_qualif_tiers_act_public CHECK (part_actionnariat_public IS NULL OR (part_actionnariat_public >= 0 AND part_actionnariat_public <= 100))');
        DB::statement('ALTER TABLE suivi_qualification_tiers ADD CONSTRAINT chk_qualif_tiers_nb_filiales CHECK (nombre_filiales IS NULL OR nombre_filiales >= 0)');
        DB::statement('ALTER TABLE suivi_qualification_tiers ADD CONSTRAINT chk_qualif_tiers_nb_agences CHECK (nombre_agences IS NULL OR nombre_agences >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('suivi_qualification_tiers');
    }
};
