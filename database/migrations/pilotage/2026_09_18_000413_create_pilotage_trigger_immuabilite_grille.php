<?php

// ADR-L5-03 — IMMUABILITE DE LA VERSION DE GRILLE ACTIVEE (MySQL 8).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_grille_scoring_immuable BEFORE UPDATE ON pilotage_grille_scoring
            FOR EACH ROW
            BEGIN
                DECLARE v_msg VARCHAR(128);
                IF OLD.statut <> 'brouillon' THEN
                    IF NOT (OLD.statut = 'actif'
                        AND NEW.statut = 'archive'
                        AND (NEW.filiale_id <=> OLD.filiale_id)
                        AND (NEW.auteur_id <=> OLD.auteur_id)
                        AND (NEW.version <=> OLD.version)
                        AND (NEW.date_effet <=> OLD.date_effet)
                        AND (NEW.score_min <=> OLD.score_min)
                        AND (NEW.created_by <=> OLD.created_by)
                        AND (NEW.created_at <=> OLD.created_at))
                    THEN
                        SET v_msg = LEFT(CONCAT('pilotage_version_figee: grille_scoring ', OLD.id, ' (statut ', OLD.statut, ') est immuable'), 128);
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                    END IF;
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_grille_scoring_immuable_del BEFORE DELETE ON pilotage_grille_scoring
            FOR EACH ROW
            BEGIN
                DECLARE v_msg VARCHAR(128);
                IF OLD.statut <> 'brouillon' THEN
                    SET v_msg = LEFT(CONCAT('pilotage_version_figee: grille_scoring ', OLD.id, ' (statut ', OLD.statut, ') ne peut pas etre supprimee'), 128);
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_critere_scoring_immuable BEFORE UPDATE ON pilotage_critere_scoring
            FOR EACH ROW
            BEGIN
                DECLARE v_statut VARCHAR(20);
                DECLARE v_msg VARCHAR(128);
                SELECT statut INTO v_statut FROM pilotage_grille_scoring WHERE id = OLD.grille_id;
                IF v_statut <> 'brouillon' THEN
                    SET v_msg = LEFT(CONCAT('pilotage_version_figee: critere_scoring ', OLD.id, ' appartient a une grille non brouillon (statut ', COALESCE(v_statut, 'NULL'), ')'), 128);
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_critere_scoring_immuable_del BEFORE DELETE ON pilotage_critere_scoring
            FOR EACH ROW
            BEGIN
                DECLARE v_statut VARCHAR(20);
                DECLARE v_msg VARCHAR(128);
                SELECT statut INTO v_statut FROM pilotage_grille_scoring WHERE id = OLD.grille_id;
                IF v_statut <> 'brouillon' THEN
                    SET v_msg = LEFT(CONCAT('pilotage_version_figee: critere_scoring ', OLD.id, ' appartient a une grille non brouillon (statut ', COALESCE(v_statut, 'NULL'), ')'), 128);
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_option_critere_immuable BEFORE UPDATE ON pilotage_option_critere
            FOR EACH ROW
            BEGIN
                DECLARE v_statut VARCHAR(20);
                DECLARE v_msg VARCHAR(128);
                SELECT g.statut INTO v_statut
                FROM pilotage_critere_scoring c
                JOIN pilotage_grille_scoring g ON g.id = c.grille_id
                WHERE c.id = OLD.critere_id;
                IF v_statut <> 'brouillon' THEN
                    SET v_msg = LEFT(CONCAT('pilotage_version_figee: option_critere ', OLD.id, ' appartient a une grille non brouillon (statut ', COALESCE(v_statut, 'NULL'), ')'), 128);
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_option_critere_immuable_del BEFORE DELETE ON pilotage_option_critere
            FOR EACH ROW
            BEGIN
                DECLARE v_statut VARCHAR(20);
                DECLARE v_msg VARCHAR(128);
                SELECT g.statut INTO v_statut
                FROM pilotage_critere_scoring c
                JOIN pilotage_grille_scoring g ON g.id = c.grille_id
                WHERE c.id = OLD.critere_id;
                IF v_statut <> 'brouillon' THEN
                    SET v_msg = LEFT(CONCAT('pilotage_version_figee: option_critere ', OLD.id, ' appartient a une grille non brouillon (statut ', COALESCE(v_statut, 'NULL'), ')'), 128);
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                END IF;
            END
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS trg_option_critere_immuable_del');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_option_critere_immuable');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_critere_scoring_immuable_del');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_critere_scoring_immuable');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_grille_scoring_immuable_del');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_grille_scoring_immuable');
    }
};
