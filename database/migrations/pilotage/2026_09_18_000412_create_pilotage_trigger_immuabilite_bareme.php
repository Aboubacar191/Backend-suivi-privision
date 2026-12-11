<?php

// ADR-L5-03 — IMMUABILITE DE LA VERSION DE BAREME ACTIVEE (MySQL 8).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_bareme_entree_immuable BEFORE UPDATE ON pilotage_bareme_entree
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
                        AND (NEW.created_by <=> OLD.created_by)
                        AND (NEW.created_at <=> OLD.created_at))
                    THEN
                        SET v_msg = LEFT(CONCAT('pilotage_version_figee: bareme_entree ', OLD.id, ' (statut ', OLD.statut, ') est immuable'), 128);
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                    END IF;
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_bareme_entree_immuable_del BEFORE DELETE ON pilotage_bareme_entree
            FOR EACH ROW
            BEGIN
                DECLARE v_msg VARCHAR(128);
                IF OLD.statut <> 'brouillon' THEN
                    SET v_msg = LEFT(CONCAT('pilotage_version_figee: bareme_entree ', OLD.id, ' (statut ', OLD.statut, ') ne peut pas etre supprime'), 128);
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_etape_bareme_immuable BEFORE UPDATE ON pilotage_etape_bareme
            FOR EACH ROW
            BEGIN
                DECLARE v_statut VARCHAR(20);
                DECLARE v_msg VARCHAR(128);
                SELECT statut INTO v_statut FROM pilotage_bareme_entree WHERE id = OLD.bareme_id;
                IF v_statut <> 'brouillon' THEN
                    SET v_msg = LEFT(CONCAT('pilotage_version_figee: etape_bareme ', OLD.id, ' appartient a un bareme non brouillon (statut ', COALESCE(v_statut, 'NULL'), ')'), 128);
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_etape_bareme_immuable_del BEFORE DELETE ON pilotage_etape_bareme
            FOR EACH ROW
            BEGIN
                DECLARE v_statut VARCHAR(20);
                DECLARE v_msg VARCHAR(128);
                SELECT statut INTO v_statut FROM pilotage_bareme_entree WHERE id = OLD.bareme_id;
                IF v_statut <> 'brouillon' THEN
                    SET v_msg = LEFT(CONCAT('pilotage_version_figee: etape_bareme ', OLD.id, ' appartient a un bareme non brouillon (statut ', COALESCE(v_statut, 'NULL'), ')'), 128);
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                END IF;
            END
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS trg_etape_bareme_immuable_del');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_etape_bareme_immuable');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_bareme_entree_immuable_del');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_bareme_entree_immuable');
    }
};
