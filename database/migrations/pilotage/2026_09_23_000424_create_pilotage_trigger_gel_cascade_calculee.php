<?php

// ADR-L6-05 — FAMILLE 3 DU GEL DE L'AGREGAT (MySQL 8).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_cascade_calculee_gel BEFORE INSERT ON pilotage_cascade_calculee
            FOR EACH ROW
            BEGIN
                DECLARE v_statut VARCHAR(20);
                DECLARE v_msg VARCHAR(128);
                SELECT statut INTO v_statut FROM pilotage_jeu_hypotheses WHERE id = NEW.jeu_id;
                IF v_statut IN ('actif', 'archive') THEN
                    SET v_msg = LEFT(CONCAT('pilotage_cascade_figee: INSERT refuse sur cascade_calculee du jeu ', NEW.jeu_id, ' (ET-P04, ADR-L6-05, statut ', v_statut, ')'), 128);
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_cascade_calculee_gel_upd BEFORE UPDATE ON pilotage_cascade_calculee
            FOR EACH ROW
            BEGIN
                DECLARE v_statut VARCHAR(20);
                DECLARE v_msg VARCHAR(128);
                SELECT statut INTO v_statut FROM pilotage_jeu_hypotheses WHERE id = NEW.jeu_id;
                IF v_statut IN ('actif', 'archive') THEN
                    SET v_msg = LEFT(CONCAT('pilotage_cascade_figee: UPDATE refuse sur cascade_calculee du jeu ', NEW.jeu_id, ' (ET-P04, ADR-L6-05, statut ', v_statut, ')'), 128);
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_cascade_calculee_gel_del BEFORE DELETE ON pilotage_cascade_calculee
            FOR EACH ROW
            BEGIN
                DECLARE v_statut VARCHAR(20);
                DECLARE v_msg VARCHAR(128);
                SELECT statut INTO v_statut FROM pilotage_jeu_hypotheses WHERE id = OLD.jeu_id;
                IF v_statut IN ('actif', 'archive') THEN
                    SET v_msg = LEFT(CONCAT('pilotage_cascade_figee: DELETE refuse sur cascade_calculee du jeu ', OLD.jeu_id, ' (ET-P04, ADR-L6-05, statut ', v_statut, ')'), 128);
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                END IF;
            END
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS trg_cascade_calculee_gel_del');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_cascade_calculee_gel_upd');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_cascade_calculee_gel');
    }
};
