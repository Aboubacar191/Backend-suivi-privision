<?php

// Decision LLM Council D1 (16/11/2026) — suivi_document_piste.
// Piece jointe (PDF, JPEG, PNG, GIF, WEBP jusqu'a 20 Mo) rattachee a une
// core_piste (et consultable depuis le core_tiers parent). Stockage sur le
// disque prive 'local' hors webroot (ET-09), livraison par URL signee
// authentifiee, archivage sans suppression physique (RG-22).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suivi_document_piste', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->foreignId('piste_id')->constrained('core_piste');

            $table->string('nom_original', 255);
            $table->string('chemin', 255);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('taille_octets');
            $table->boolean('archive')->default(false);

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('piste_id');
            $table->index(['piste_id', 'archive'], 'ix_document_piste_actif');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement('ALTER TABLE suivi_document_piste ADD CONSTRAINT chk_document_piste_taille_positive CHECK (taille_octets > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('suivi_document_piste');
    }
};
