<?php

// ARCHI-L2 § modele_donnees « core.piste_categorie_solution » —
// docs/schema-donnees.md lignes 275-303. Objet [A MIGRER — validation MOA
// requise] VALIDE MOA le 14/09/2026 (docs/decisions.md), attendu en L2.
// Nature Commerciale. EF-7.8.
//
// ELLE VIT DANS core, PAS DANS suivi : pilotage doit la lire pour proposer
// la ligne d'offre (EF-P2.2, EF-P2.3), et pilotage ne reference jamais
// suivi (regle 1 de CLAUDE.md). Ne se confond pas avec
// suivi.solution_existante (solutions EN PLACE, lot L3).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.piste_categorie_solution', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->foreignId('piste_id')->constrained('core.piste');
            $table->foreignId('categorie_solution_id')->constrained('core.categorie_solution');

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->unique(['piste_id', 'categorie_solution_id']);

            $table->index('filiale_id');
            // categorie_solution_id : sens INVERSE, trouver les lignes
            // d'offre candidates via pilotage.ligne_offre_categorie (EF-P2.2).
            $table->index('categorie_solution_id');
            $table->index('created_by');
            $table->index('updated_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core.piste_categorie_solution');
    }
};
