<?php

// ARCHI-L4 § modele_donnees « suivi.validation_devis » —
// docs/schema-donnees.md lignes 523-525. Circuit de validation d'un devis
// (RG-31), une ligne par NIVEAU et par cycle de soumission
// (Suivi\Services\CircuitValidationDevis, mission separee).
//
// SEPARATION DES TACHES GARANTIE PAR UN TRIGGER (voir migration 000340,
// ADR-L4-04) : un valideur ne peut pas valider un devis dont il est
// l'auteur.
//
// TRIGGER D'IMMUTABILITE (voir migration 000330, ADR-L4-05) : une ligne
// decidee (decide_at IS NOT NULL) n'est plus modifiable, et ne se supprime
// jamais.
//
// AUCUNE SUPPRESSION PHYSIQUE : un circuit abandonne se lit dans ses lignes
// 'rejete', il ne s'efface pas.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suivi.validation_devis', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->foreignId('devis_id')->constrained('core.devis');
            $table->foreignId('valideur_id')->nullable()->constrained('core.utilisateur');

            $table->smallInteger('niveau'); // RG-31 : 1 ou 2
            $table->string('decision', 12)->default('en_attente');
            $table->text('commentaire')->nullable();

            // Liste de codes separes par des virgules, produite par
            // ControleRemise (mission separee), jamais une phrase libre.
            $table->string('motif_declenchement', 255);

            $table->timestampTz('decide_at')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('devis_id');
            $table->index('valideur_id');
            $table->index('created_by');
            $table->index('updated_by');
            $table->index('decision');
        });

        DB::statement('ALTER TABLE suivi.validation_devis ADD CONSTRAINT chk_validation_devis_niveau
                       CHECK (niveau IN (1, 2))');

        DB::statement("ALTER TABLE suivi.validation_devis ADD CONSTRAINT chk_validation_devis_decision
                       CHECK (decision IN ('en_attente','approuve','rejete'))");

        DB::statement("ALTER TABLE suivi.validation_devis ADD CONSTRAINT chk_validation_devis_motif_non_vide
                       CHECK (btrim(motif_declenchement) <> '')");

        // Une decision a toujours un decideur et une date, une attente n'en
        // a jamais.
        DB::statement("ALTER TABLE suivi.validation_devis ADD CONSTRAINT chk_validation_devis_coherence_decision
                       CHECK ((decision = 'en_attente') = (valideur_id IS NULL AND decide_at IS NULL))");

        // Un rejet est motive : le valideur ne decide pas a l'aveugle.
        DB::statement("ALTER TABLE suivi.validation_devis ADD CONSTRAINT chk_validation_devis_rejet_motive
                       CHECK (decision <> 'rejete' OR (commentaire IS NOT NULL AND btrim(commentaire) <> ''))");

        // DERIVE — au plus une validation en attente par devis et par
        // niveau. Un devis rejete, corrige et resoumis ouvre un second
        // cycle sur le meme niveau : l'index partiel autorise les cycles
        // successifs et interdit le doublon simultane.
        DB::statement('CREATE UNIQUE INDEX uq_validation_devis_en_attente
                       ON suivi.validation_devis (devis_id, niveau)
                       WHERE decision = \'en_attente\'');

        // DERIVE (ARCHI-L4, index prescrit) — file d'attente du valideur,
        // l'ecran le plus sollicite du circuit. Reste petit alors que la
        // table grossit, parce que les lignes decidees en sortent.
        DB::statement('CREATE INDEX ix_validation_devis_file_attente
                       ON suivi.validation_devis (filiale_id, niveau, created_at)
                       WHERE decision = \'en_attente\'');
    }

    public function down(): void
    {
        Schema::dropIfExists('suivi.validation_devis');
    }
};
