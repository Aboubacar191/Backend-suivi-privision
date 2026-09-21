<?php

// ARCHI-L5 § modele_donnees « pilotage.entree_pipeline » —
// docs/schema-donnees.md lignes 558-563. RG-P03, RG-P04, RG-P05, EF-P3.4,
// EF-P3.6, EF-P5.3. TABLE CENTRALE DU LOT : c'est elle qui porte le gel de
// RG-P04. Nature Commerciale.
//
// probabilite_base et plafond sont des COPIES de l'etape choisie et de la
// DERNIERE etape du barème, jamais des derivees (ADR-L5-02, pilier 1).
// concurrence_a_entree est une COPIE de core.piste.concurrence au moment de
// l'entree, dans une colonne distincte : RG-P05 peut faire varier la
// concurrence de la piste sans jamais atteindre cette base.
//
// Le TRIGGER D'IMMUABILITE trg_entree_pipeline_gel (RG-P04, ADR-L5-02) est
// pose par la migration 2026_09_18_000414, en fin de plage : il refuse
// toute modification de piste_id, bareme_id, etape_bareme_id,
// concurrence_a_entree, plafond et date_entree, sans exception ; il refuse
// la modification de probabilite_base sauf si corrige_par et
// motif_correction sont renseignes par le MEME UPDATE (EF-P3.6). Restent
// librement modifiables : ligne_offre_id (RG-P02) et montant_estime
// (EF-P5.3) — le gel est PAR COLONNE, pas par ligne.
//
// AUCUNE SUPPRESSION PHYSIQUE. AUCUNE FK vers le schema suivi.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pilotage.entree_pipeline', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filiale_id')->constrained('core.filiale');

            // Une seule entree par piste, jamais rejouee (RG-P04) : le
            // 409 de POST /pilotage/pistes/{id}/entree est un refus de
            // BASE, jamais un simple controle applicatif.
            $table->foreignId('piste_id')->unique()->constrained('core.piste');
            $table->foreignId('ligne_offre_id')->constrained('pilotage.ligne_offre');
            $table->date('date_entree');

            // Barème et etape retenus, conserves pour audit du calcul.
            $table->foreignId('bareme_id')->constrained('pilotage.bareme_entree');
            $table->foreignId('etape_bareme_id')->constrained('pilotage.etape_bareme');
            $table->string('concurrence_a_entree', 8);

            // Figes a l'entree : ni le barème ni la concurrence ne les
            // recalculent (ADR-L5-02).
            $table->decimal('probabilite_base', 5, 4);
            $table->decimal('plafond', 5, 4);

            // Auteur de l'entree au pipeline, distinct des colonnes
            // d'audit generiques created_by/updated_by.
            $table->foreignId('auteur_id')->constrained('core.utilisateur');

            // Jamais ecrase par le montant d'un devis (docs/calculs.md § 2,
            // ADR-L5-05) : modifiable tant qu'aucune offre n'est emise
            // (EF-P5.3).
            $table->bigInteger('montant_estime');

            $table->foreignId('corrige_par')->nullable()->constrained('core.utilisateur');
            $table->string('motif_correction', 255)->nullable(); // EF-P3.6

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('ligne_offre_id');
            $table->index('bareme_id');
            $table->index('etape_bareme_id');
            $table->index('auteur_id');
            $table->index('corrige_par');
            $table->index('created_by');
            $table->index('updated_by');

            // Axe d'agregation de la vue pipeline (EF-P5.4, EF-P5.5).
            $table->index(['filiale_id', 'ligne_offre_id']);
        });

        DB::statement("ALTER TABLE pilotage.entree_pipeline ADD CONSTRAINT chk_entree_pipeline_concurrence
                       CHECK (concurrence_a_entree IN ('oui', 'non', 'inconnu'))");

        // Bornes dissymetriques ASSUMEES : plafond provient toujours d'une
        // etape (EF-P3.2, [0,01 ; 0,99]) ; base peut avoir ete corrigee a la
        // main (EF-P3.6) et n'est plus tenue par le barème.
        DB::statement('ALTER TABLE pilotage.entree_pipeline ADD CONSTRAINT chk_entree_pipeline_probas
                       CHECK (probabilite_base BETWEEN 0.0001 AND 1.0000
                              AND plafond BETWEEN 0.0100 AND 0.9900
                              AND probabilite_base <= plafond)');

        DB::statement('ALTER TABLE pilotage.entree_pipeline ADD CONSTRAINT chk_entree_pipeline_montant
                       CHECK (montant_estime >= 0)');

        // EF-P3.6 : correction reservee au responsable, motif obligatoire.
        DB::statement("ALTER TABLE pilotage.entree_pipeline ADD CONSTRAINT chk_entree_pipeline_correction
                       CHECK ((corrige_par IS NULL) = (motif_correction IS NULL)
                              AND (motif_correction IS NULL OR btrim(motif_correction) <> ''))");
    }

    public function down(): void
    {
        Schema::dropIfExists('pilotage.entree_pipeline');
    }
};
