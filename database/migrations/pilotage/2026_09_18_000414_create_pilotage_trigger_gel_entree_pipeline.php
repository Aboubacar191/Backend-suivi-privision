<?php

// ADR-L5-02 — TROISIEME PILIER DU GEL DE RG-P04. Trigger
// trg_entree_pipeline_gel, BEFORE UPDATE sur pilotage.entree_pipeline :
// refuse toute modification de piste_id, bareme_id, etape_bareme_id,
// concurrence_a_entree, plafond et date_entree, SANS AUCUNE EXCEPTION ;
// refuse la modification de probabilite_base SAUF lorsque corrige_par et
// motif_correction sont renseignes par le MEME UPDATE — unique derogation,
// celle d'EF-P3.6, un acte humain motive et trace.
//
// Restent librement modifiables : ligne_offre_id (RG-P02) et
// montant_estime (EF-P5.3) — LE GEL EST PAR COLONNE, PAS PAR LIGNE. Aucune
// exception n'est necessaire pour elles : ce trigger ne les inspecte pas.
//
// Violation -> le service (mission separee) traduit en 409 code
// 'entree_figee', jamais un 500.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION pilotage.trg_entree_pipeline_gel() RETURNS trigger AS $$
            BEGIN
                IF NEW.piste_id IS DISTINCT FROM OLD.piste_id
                    OR NEW.bareme_id IS DISTINCT FROM OLD.bareme_id
                    OR NEW.etape_bareme_id IS DISTINCT FROM OLD.etape_bareme_id
                    OR NEW.concurrence_a_entree IS DISTINCT FROM OLD.concurrence_a_entree
                    OR NEW.plafond IS DISTINCT FROM OLD.plafond
                    OR NEW.date_entree IS DISTINCT FROM OLD.date_entree
                THEN
                    RAISE EXCEPTION 'pilotage_entree_figee: colonne gelee de entree_pipeline % modifiee (RG-P04)', OLD.id;
                END IF;

                IF NEW.probabilite_base IS DISTINCT FROM OLD.probabilite_base THEN
                    IF NEW.corrige_par IS NULL
                        OR NEW.motif_correction IS NULL
                        OR btrim(NEW.motif_correction) = ''
                    THEN
                        RAISE EXCEPTION 'pilotage_entree_figee: correction de probabilite_base sur % sans corrige_par ni motif_correction (EF-P3.6)', OLD.id;
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
        SQL);

        DB::statement('CREATE TRIGGER trg_entree_pipeline_gel
                       BEFORE UPDATE ON pilotage.entree_pipeline
                       FOR EACH ROW EXECUTE FUNCTION pilotage.trg_entree_pipeline_gel()');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS trg_entree_pipeline_gel ON pilotage.entree_pipeline');
        DB::statement('DROP FUNCTION IF EXISTS pilotage.trg_entree_pipeline_gel()');
    }
};
