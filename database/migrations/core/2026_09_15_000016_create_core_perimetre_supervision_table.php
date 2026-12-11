<?php

// ARCHI-L1 § modele_donnees « core_perimetre_supervision ». Table lue a
// CHAQUE requete d'un compte groupe (CA-15). Le retrait d'une ligne est une
// SUPPRESSION physique assumee : le perimetre est un etat courant, pas un
// historique — l'historique est dans core_journal_audit (avant/apres).
// DEROGATION MOTIVEE ($timestamps = false cote modele) : attribue_par et
// attribue_at remplacent created_by/created_at ; pas d'updated_by/updated_at,
// une ligne de perimetre ne se modifie pas, elle est creee ou supprimee.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_perimetre_supervision', function (Blueprint $table) {
            $table->id();

            $table->foreignId('utilisateur_id')->constrained('core_utilisateur');
            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->foreignId('attribue_par')->constrained('core_utilisateur'); // RG-06
            $table->timestampTz('attribue_at')->useCurrent();

            // Sert aussi d'index de lecture, utilisateur_id en tete : c'est
            // l'acces du Global Scope.
            $table->unique(['utilisateur_id', 'filiale_id']);
            $table->index('filiale_id');
            $table->index('attribue_par');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_perimetre_supervision');
    }
};
