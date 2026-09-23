<?php

// ARCHI-L6 § modele_donnees « pilotage.suivi_periode » —
// docs/schema-donnees.md lignes 598-601. EF-P7.3 a EF-P7.6, RG-P15, RG-P16,
// RG-P17, ET-P04. Table de SNAPSHOT (ADR-L6-03) : REECRITE (upsert) sur la
// cle naturelle (jeu_id, mois), jamais accumulee. Nature Commerciale.
//
// CHECK (pipeline_pondere <= pipeline_brut) : le pondere est le brut
// multiplie par des probabilites toutes inferieures ou egales a 1 — filet
// contre la faute exacte que RG-P17 interdit (CDC § 12.3).
//
// statut est CALCULE (Pilotage\Services\EvaluateurStatut, mission separee),
// jamais saisi.
//
// TABLE EN UPSERT SEUL : aucun DELETE, jamais. AUCUNE COLONNE rythme_offres,
// rythme_rdv, rythme_pistes NI statut_precedent : DERIVES a la lecture
// (ADR-L6-03).
//
// GEL (ADR-L6-05) : trigger trg_suivi_periode_gel, pose par la migration
// 2026_09_23_000425, en fin de plage — refuse TOUT DELETE sans condition,
// et refuse INSERT/UPDATE lorsque le jeu parent est 'archive'.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pilotage.suivi_periode', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filiale_id')->constrained('core.filiale');

            $table->foreignId('jeu_id')->constrained('pilotage.jeu_hypotheses');

            $table->date('mois');

            $table->bigInteger('ca_signe');
            $table->integer('affaires');
            $table->integer('offres_emises');
            $table->integer('rdv_effectues');
            $table->integer('pistes_qualifiees');
            $table->bigInteger('pipeline_brut');
            $table->bigInteger('pipeline_pondere');

            $table->string('statut', 10);
            $table->timestampTz('calcule_at');

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('jeu_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        // CLE NATURELLE DE L'UPSERT : deux executions le meme jour de la
        // tache planifiee produisent une ligne, pas deux (idempotence).
        DB::statement('CREATE UNIQUE INDEX uq_suivi_periode ON pilotage.suivi_periode (jeu_id, mois)');

        DB::statement('ALTER TABLE pilotage.suivi_periode ADD CONSTRAINT chk_suivi_periode_mois
                       CHECK (EXTRACT(DAY FROM mois) = 1)');

        DB::statement('ALTER TABLE pilotage.suivi_periode ADD CONSTRAINT chk_suivi_periode_montants
                       CHECK (ca_signe >= 0 AND pipeline_brut >= 0 AND pipeline_pondere >= 0)');

        DB::statement('ALTER TABLE pilotage.suivi_periode ADD CONSTRAINT chk_suivi_periode_volumes
                       CHECK (affaires >= 0 AND offres_emises >= 0 AND rdv_effectues >= 0 AND pistes_qualifiees >= 0)');

        // Filet contre la faute exacte que RG-P17 interdit (CDC § 12.3).
        DB::statement('ALTER TABLE pilotage.suivi_periode ADD CONSTRAINT chk_suivi_periode_pipeline_pondere
                       CHECK (pipeline_pondere <= pipeline_brut)');

        DB::statement("ALTER TABLE pilotage.suivi_periode ADD CONSTRAINT chk_suivi_periode_statut
                       CHECK (statut IN ('securise', 'vigilance', 'risque'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('pilotage.suivi_periode');
    }
};
