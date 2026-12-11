<?php

// ADR-L5-02 — TROISIEME PILIER DU GEL DE RG-P04 (MySQL 8).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_entree_pipeline_gel BEFORE UPDATE ON pilotage_entree_pipeline
            FOR EACH ROW
            BEGIN
                DECLARE v_msg VARCHAR(128);
                IF NOT (NEW.piste_id <=> OLD.piste_id)
                    OR NOT (NEW.bareme_id <=> OLD.bareme_id)
                    OR NOT (NEW.etape_bareme_id <=> OLD.etape_bareme_id)
                    OR NOT (NEW.concurrence_a_entree <=> OLD.concurrence_a_entree)
                    OR NOT (NEW.plafond <=> OLD.plafond)
                    OR NOT (NEW.date_entree <=> OLD.date_entree)
                THEN
                    SET v_msg = LEFT(CONCAT('pilotage_entree_figee: colonne gelee de entree_pipeline ', OLD.id, ' modifiee (RG-P04)'), 128);
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                END IF;

                IF NOT (NEW.probabilite_base <=> OLD.probabilite_base) THEN
                    IF NEW.corrige_par IS NULL
                        OR NEW.motif_correction IS NULL
                        OR TRIM(NEW.motif_correction) = ''
                    THEN
                        SET v_msg = LEFT(CONCAT('pilotage_entree_figee: correction de probabilite_base sur ', OLD.id, ' sans corrige_par ni motif_correction (EF-P3.6)'), 128);
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                    END IF;
                END IF;
            END
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS trg_entree_pipeline_gel');
    }
};
