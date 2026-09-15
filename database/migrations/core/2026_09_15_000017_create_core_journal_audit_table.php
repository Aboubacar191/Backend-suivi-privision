<?php

// ARCHI-L1 § modele_donnees « core.journal_audit ». Exige par CA-14 et CA-17
// (journalisation d'un refus de perimetre avec l'IP). Pas de filiale_id
// (conforme docs/schema-donnees.md) : le journal est transverse et couvre des
// refus portant justement sur une filiale non autorisee — le contexte refuse
// est stocke dans apres->filiale_demandee. Pas de created_at/updated_at : une
// ligne de journal s'insere, ne se modifie jamais et ne se supprime jamais
// ($timestamps = false cote modele).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.journal_audit', function (Blueprint $table) {
            $table->id();

            $table->foreignId('utilisateur_id')->nullable()->constrained('core.utilisateur');
            $table->string('action', 60);
            $table->string('objet_type', 60)->nullable(); // morph map, jamais un FQCN
            $table->unsignedBigInteger('objet_id')->nullable();
            $table->jsonb('avant')->nullable();
            $table->jsonb('apres')->nullable();
            $table->string('ip', 45); // tient une IPv6, varchar et non inet
            $table->timestampTz('date')->useCurrent();

            $table->index('action');
        });

        DB::statement('ALTER TABLE core.journal_audit ADD CONSTRAINT chk_journal_audit_objet
                       CHECK ((objet_type IS NULL) = (objet_id IS NULL))');

        // Index composites imposes par ARCHI-L1 : (objet_type, objet_id),
        // (date DESC), (utilisateur_id, date DESC). Ordre DESC non portable
        // par le Blueprint : index crees en SQL brut.
        DB::statement('CREATE INDEX ix_journal_audit_objet ON core.journal_audit (objet_type, objet_id)');
        DB::statement('CREATE INDEX ix_journal_audit_date ON core.journal_audit (date DESC)');
        DB::statement('CREATE INDEX ix_journal_audit_utilisateur_date ON core.journal_audit (utilisateur_id, date DESC)');
    }

    public function down(): void
    {
        Schema::dropIfExists('core.journal_audit');
    }
};
