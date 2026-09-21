<?php

// ARCHI-L5 § modele_donnees « pilotage.ligne_offre_categorie » —
// docs/schema-donnees.md ligne 539. EF-P2.2 (Should) : rattachement d'une
// ligne d'offre a une ou plusieurs categories de solutions du CRM, pour
// PROPOSER automatiquement la ligne d'offre d'une piste (RG-P02). Nature
// Commerciale.
//
// core.categorie_solution EST LA TABLE PIVOT VOULUE entre ce qui est
// INSTALLE chez le tiers (suivi.solution_existante) et ce qui est VENDU
// (pilotage.ligne_offre) : les deux pointent vers core, jamais l'un vers
// l'autre (regle 1 de CLAUDE.md). AUCUNE FK vers le schema suivi.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pilotage.ligne_offre_categorie', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->foreignId('ligne_offre_id')->constrained('pilotage.ligne_offre');
            $table->foreignId('categorie_solution_id')->constrained('core.categorie_solution');

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('ligne_offre_id');
            $table->index('categorie_solution_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        // Un doublon double silencieusement le poids d'une categorie dans
        // la PROPOSITION de ligne d'offre (RG-P02) : defaut silencieux,
        // donc contrainte en base.
        DB::statement('CREATE UNIQUE INDEX uq_ligne_offre_categorie
                       ON pilotage.ligne_offre_categorie (ligne_offre_id, categorie_solution_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('pilotage.ligne_offre_categorie');
    }
};
