<?php

// ARCHI-L6 § modele_donnees « pilotage.repartition_commercial » —
// docs/schema-donnees.md ligne 591-592. EF-P6.4 (priorite Should), EF-P7.8.
// Nature Commerciale.
//
// SOMME DES PARTS = 1,0000 SI LA TABLE EST NON VIDE : EF-P6.4 est Should,
// la repartition PEUT ETRE ABSENTE (zero ligne est valide) — son absence
// signifie que EF-P7.8 (cascade par commercial) n'est pas decline.
//
// REGLE D'ECRITURE, portee par le service (mission separee) et non par une
// FK composite : l'utilisateur vise appartient a la filiale du jeu et porte
// le role 'commercial' ou 'responsable_commercial'. AUCUNE FK COMPOSITE
// vers (core.utilisateur.id, filiale_id) : core.utilisateur.filiale_id est
// NULLABLE (comptes groupe), meme arbitrage que RG-P02 sur
// core.affectation_piste.
//
// GEL (ADR-L6-05) : trigger trg_repartition_commercial_gel, pose par la
// migration 2026_09_23_000423, en fin de plage.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pilotage.repartition_commercial', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filiale_id')->constrained('core.filiale');

            $table->foreignId('jeu_id')->constrained('pilotage.jeu_hypotheses');
            $table->foreignId('utilisateur_id')->constrained('core.utilisateur');

            $table->decimal('part', 5, 4);

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('jeu_id');
            $table->index('utilisateur_id');
            $table->index('created_by');
            $table->index('updated_by');

            // DERIVE — acces « mes objectifs » du commercial, et ce qui
            // porte sa Policy (JeuHypothesesPolicy::view, ADR-L6-09).
            $table->index(['utilisateur_id', 'jeu_id']);
        });

        DB::statement('CREATE UNIQUE INDEX uq_repartition_commercial ON pilotage.repartition_commercial (jeu_id, utilisateur_id)');

        DB::statement('ALTER TABLE pilotage.repartition_commercial ADD CONSTRAINT chk_repartition_commercial_part
                       CHECK (part > 0 AND part <= 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('pilotage.repartition_commercial');
    }
};
