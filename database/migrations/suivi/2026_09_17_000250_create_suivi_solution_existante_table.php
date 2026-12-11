<?php

// ARCHI-L3 § modele_donnees « suivi_solution_existante » —
// docs/schema-donnees.md lignes 498-499. Solutions EN PLACE chez le tiers, a
// ne jamais confondre avec core_piste_categorie_solution (ce qui est VISE).
// Nature Commerciale.
//
// SIGNALE (AMB-L3-02, cf rapport de livraison) : docs/api.md n'expose aucune
// route pour cette table. Elle est migree ici parce qu'ARCHI-L2 l'y rattache
// nommement ; ses routes restent a publier (mission API-L3 separee).
//
// AUCUNE FK vers le schema pilotage. Le rapprochement solution installee /
// offre passe par core_categorie_solution, jamais par une FK directe vers
// pilotage_ligne_offre.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suivi_solution_existante', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->foreignId('tiers_id')->constrained('core_tiers');
            $table->foreignId('categorie_solution_id')->constrained('core_categorie_solution');

            $table->text('detail')->nullable();
            $table->date('date_acquisition')->nullable(); // date metier sans heure
            $table->string('fournisseur', 150)->nullable();

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('tiers_id');
            $table->index('categorie_solution_id');
            $table->index('created_by');
            $table->index('updated_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suivi_solution_existante');
    }
};
