<?php

// ADR-L6-05 — FAMILLE 4 DU GEL DE L'AGREGAT (MySQL 8).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_suivi_periode_gel BEFORE INSERT ON pilotage_suivi_periode
            FOR EACH ROW
            BEGIN
                DECLARE v_statut VARCHAR(20);
                DECLARE v_msg VARCHAR(128);
                SELECT statut INTO v_statut FROM pilotage_jeu_hypotheses WHERE id = NEW.jeu_id;
                IF v_statut = 'archive' THEN
                    SET v_msg = LEFT(CONCAT('pilotage_periode_archivee: INSERT refuse sur pilotage_suivi_periode du jeu ', NEW.jeu_id, ' (ET-P04, ADR-L6-05, jeu archive)'), 128);
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_suivi_periode_gel_upd BEFORE UPDATE ON pilotage_suivi_periode
            FOR EACH ROW
            BEGIN
                DECLARE v_statut VARCHAR(20);
                DECLARE v_msg VARCHAR(128);
                SELECT statut INTO v_statut FROM pilotage_jeu_hypotheses WHERE id = NEW.jeu_id;
                IF v_statut = 'archive' THEN
                    SET v_msg = LEFT(CONCAT('pilotage_periode_archivee: UPDATE refuse sur pilotage_suivi_periode du jeu ', NEW.jeu_id, ' (ET-P04, ADR-L6-05, jeu archive)'), 128);
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_suivi_periode_gel_del BEFORE DELETE ON pilotage_suivi_periode
            FOR EACH ROW
            BEGIN
                DECLARE v_msg VARCHAR(128);
                SET v_msg = LEFT(CONCAT('pilotage_periode_archivee: suppression refusee sur pilotage_suivi_periode ', OLD.id, ' (RG-P20, table en upsert seul)'), 128);
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
            END
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS trg_suivi_periode_gel_del');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_suivi_periode_gel_upd');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_suivi_periode_gel');
    }
};
