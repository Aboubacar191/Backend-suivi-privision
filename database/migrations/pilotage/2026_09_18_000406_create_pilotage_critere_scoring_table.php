<?php

// ARCHI-L5 § modele_donnees « pilotage.critere_scoring » —
// docs/schema-donnees.md lignes 552-553. EF-P4.1, EF-P4.7, EF-P4.8, RG-P05,
// RG-P06. Nature Commerciale.
//
// source_preremplissage est une LISTE BLANCHE : elle dit DE QUOI le critere
// se prerempli, jamais AVEC QUOI (ADR-L5-06). 'couverture_decisionnelle'
// (EF-P4.7, RG-P06), 'concurrence' (RG-P05), 'porteur_interne' (EF-P4.8,
// Could, declare mais NON implemente en L5). Le lien vers la couverture
// decisionnelle passe par Core\Contracts\FournisseurCouvertureDecisionnelle,
// jamais par une colonne ni une FK vers le schema suivi.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pilotage.critere_scoring', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->foreignId('grille_id')->constrained('pilotage.grille_scoring');

            $table->string('libelle', 120);
            $table->text('description')->nullable();
            $table->smallInteger('ordre');
            $table->string('source_preremplissage', 40)->nullable();

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('grille_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement('ALTER TABLE pilotage.critere_scoring ADD CONSTRAINT chk_critere_scoring_libelle
                       CHECK (btrim(libelle) <> \'\')');

        DB::statement("ALTER TABLE pilotage.critere_scoring ADD CONSTRAINT chk_critere_scoring_source
                       CHECK (source_preremplissage IS NULL
                              OR source_preremplissage IN ('couverture_decisionnelle', 'concurrence', 'porteur_interne'))");

        DB::statement('CREATE UNIQUE INDEX uq_critere_scoring_ordre
                       ON pilotage.critere_scoring (grille_id, ordre)');
    }

    public function down(): void
    {
        Schema::dropIfExists('pilotage.critere_scoring');
    }
};
