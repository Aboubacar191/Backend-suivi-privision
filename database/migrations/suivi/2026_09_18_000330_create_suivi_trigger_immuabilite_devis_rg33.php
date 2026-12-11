<?php

// ARCHI-L4 ADR-L4-05 — RG-33 : un devis valide ou emis n'est plus modifiable.
// Version MySQL 8 : un trigger par evenement (BEFORE INSERT, BEFORE UPDATE,
// BEFORE DELETE), levant SQLSTATE '23000' via SIGNAL.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_ligne_devis_immuable BEFORE INSERT ON suivi_ligne_devis
            FOR EACH ROW
            BEGIN
                DECLARE v_statut VARCHAR(30);
                DECLARE v_msg VARCHAR(128);
                SELECT statut INTO v_statut FROM core_devis WHERE id = NEW.devis_id;
                IF v_statut IS NULL OR v_statut NOT IN ('brouillon', 'en_validation') THEN
                    SET v_msg = LEFT(CONCAT('RG-33 : ligne_devis non modifiable (devis ', COALESCE(NEW.devis_id, 0), ' au statut ', COALESCE(v_statut, 'NULL'), ')'), 128);
                    SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = v_msg;
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_ligne_devis_immuable_upd BEFORE UPDATE ON suivi_ligne_devis
            FOR EACH ROW
            BEGIN
                DECLARE v_statut VARCHAR(30);
                DECLARE v_msg VARCHAR(128);
                SELECT statut INTO v_statut FROM core_devis WHERE id = COALESCE(NEW.devis_id, OLD.devis_id);
                IF v_statut IS NULL OR v_statut NOT IN ('brouillon', 'en_validation') THEN
                    SET v_msg = LEFT(CONCAT('RG-33 : ligne_devis ', OLD.id, ' non modifiable (devis ', OLD.devis_id, ' au statut ', COALESCE(v_statut, 'NULL'), ')'), 128);
                    SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = v_msg;
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_ligne_devis_immuable_del BEFORE DELETE ON suivi_ligne_devis
            FOR EACH ROW
            BEGIN
                DECLARE v_statut VARCHAR(30);
                DECLARE v_msg VARCHAR(128);
                SELECT statut INTO v_statut FROM core_devis WHERE id = OLD.devis_id;
                IF v_statut IS NULL OR v_statut NOT IN ('brouillon', 'en_validation') THEN
                    SET v_msg = LEFT(CONCAT('RG-33 : ligne_devis ', OLD.id, ' non modifiable (devis ', OLD.devis_id, ' au statut ', COALESCE(v_statut, 'NULL'), ')'), 128);
                    SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = v_msg;
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_validation_devis_immuable BEFORE UPDATE ON suivi_validation_devis
            FOR EACH ROW
            BEGIN
                DECLARE v_msg VARCHAR(128);
                IF OLD.decide_at IS NOT NULL THEN
                    SET v_msg = LEFT(CONCAT('RG-33 : validation_devis ', OLD.id, ' deja decidee, non modifiable'), 128);
                    SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = v_msg;
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_validation_devis_immuable_del BEFORE DELETE ON suivi_validation_devis
            FOR EACH ROW
            BEGIN
                DECLARE v_msg VARCHAR(128);
                SET v_msg = LEFT(CONCAT('RG-33 : validation_devis ', OLD.id, ' ne peut pas etre supprimee'), 128);
                SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = v_msg;
            END
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS trg_validation_devis_immuable_del');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_validation_devis_immuable');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_ligne_devis_immuable_del');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_ligne_devis_immuable_upd');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_ligne_devis_immuable');
    }
};
