<?php

// ARCHI-L6 § modele_donnees « pilotage.cascade_calculee » —
// docs/schema-donnees.md lignes 594-596. EF-P7.1, EF-P7.2, EF-P7.9, RG-P18,
// ET-P04. Table de RESULTAT (ADR-L6-03) : figee avec son jeu des
// l'activation. Nature Commerciale.
//
// ligne_offre_id NULL = LIGNE DE TOTAL DE LA FILIALE (dictionnaire ligne
// 595). C'est la SEULE colonne du module ou null porte une valeur metier
// plutot qu'une absence (prolonge la regle du null d'ADR-L5-06).
//
// ENTIERS AU SENS FORT (standards.volumes_entiers) pour affaires, offres,
// rdv_requis, pistes_requises : arrondis au SUPERIEUR a chaque etage
// (RG-P18, ADR-L6-01), jamais un decimal arrondi a l'affichage.
//
// CHECK (offres >= affaires) : le taux de closing est strictement
// inferieur a 1, il faut toujours au moins autant d'offres que d'affaires —
// filet contre une inversion de la division, la faute la plus probable de
// toute la cascade (CDC § 12.3).
//
// AUCUNE COLONNE utilisateur_id (la cascade par commercial est DERIVEE,
// EF-P7.8) NI ecart_arrondi (DERIVE, RG-P18) — ADR-L6-03.
//
// GEL (ADR-L6-05) : trigger trg_cascade_calculee_gel, pose par la migration
// 2026_09_23_000424, en fin de plage — aucun INSERT/UPDATE/DELETE lorsque
// le jeu parent est 'actif' ou 'archive'.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pilotage.cascade_calculee', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filiale_id')->constrained('core.filiale');

            $table->foreignId('jeu_id')->constrained('pilotage.jeu_hypotheses');
            $table->foreignId('ligne_offre_id')->nullable()->constrained('pilotage.ligne_offre');

            $table->bigInteger('objectif_ligne');
            $table->integer('affaires');
            $table->integer('offres');
            $table->bigInteger('pipeline_requis');
            $table->integer('rdv_requis');
            $table->integer('pistes_requises');

            $table->timestampTz('calcule_at');

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('jeu_id');
            $table->index('ligne_offre_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        // SANS CET INDEX PARTIEL, RIEN N'EMPECHE DEUX LIGNES DE TOTAL pour
        // le meme jeu : NULL n'est jamais egal a NULL en PostgreSQL, un
        // UNIQUE (jeu_id, ligne_offre_id) ordinaire les laisserait passer.
        DB::statement('CREATE UNIQUE INDEX uq_cascade_total ON pilotage.cascade_calculee (jeu_id) WHERE ligne_offre_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX uq_cascade_ligne ON pilotage.cascade_calculee (jeu_id, ligne_offre_id) WHERE ligne_offre_id IS NOT NULL');

        DB::statement('ALTER TABLE pilotage.cascade_calculee ADD CONSTRAINT chk_cascade_calculee_montants
                       CHECK (objectif_ligne >= 0 AND pipeline_requis >= 0)');

        DB::statement('ALTER TABLE pilotage.cascade_calculee ADD CONSTRAINT chk_cascade_calculee_volumes
                       CHECK (affaires >= 0 AND offres >= 0 AND rdv_requis >= 0 AND pistes_requises >= 0)');

        // Filet contre l'inversion de la division (RG-P18).
        DB::statement('ALTER TABLE pilotage.cascade_calculee ADD CONSTRAINT chk_cascade_calculee_offres_vs_affaires
                       CHECK (offres >= affaires)');
    }

    public function down(): void
    {
        Schema::dropIfExists('pilotage.cascade_calculee');
    }
};
