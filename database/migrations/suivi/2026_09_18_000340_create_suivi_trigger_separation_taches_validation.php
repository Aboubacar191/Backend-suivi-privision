<?php

// ARCHI-L4 ADR-L4-04 — RG-31 : un valideur ne peut pas valider un devis dont
// il est l'auteur. Version MySQL 8 : triggers BEFORE INSERT et BEFORE UPDATE.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_validation_devis_separation_taches BEFORE INSERT ON suivi_validation_devis
            FOR EACH ROW
            BEGIN
                DECLARE v_auteur BIGINT UNSIGNED;
                DECLARE v_msg VARCHAR(128);
                IF NEW.valideur_id IS NOT NULL THEN
                    SELECT created_by INTO v_auteur FROM core_devis WHERE id = NEW.devis_id;
                    IF v_auteur IS NOT NULL AND NEW.valideur_id = v_auteur THEN
                        SET v_msg = LEFT(CONCAT('RG-31 : le valideur ', NEW.valideur_id, ' ne peut pas etre l auteur du devis ', NEW.devis_id), 128);
                        SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = v_msg;
                    END IF;
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_validation_devis_separation_taches_upd BEFORE UPDATE ON suivi_validation_devis
            FOR EACH ROW
            BEGIN
                DECLARE v_auteur BIGINT UNSIGNED;
                DECLARE v_msg VARCHAR(128);
                IF NEW.valideur_id IS NOT NULL THEN
                    SELECT created_by INTO v_auteur FROM core_devis WHERE id = NEW.devis_id;
                    IF v_auteur IS NOT NULL AND NEW.valideur_id = v_auteur THEN
                        SET v_msg = LEFT(CONCAT('RG-31 : le valideur ', NEW.valideur_id, ' ne peut pas etre l auteur du devis ', NEW.devis_id), 128);
                        SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = v_msg;
                    END IF;
                END IF;
            END
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS trg_validation_devis_separation_taches_upd');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_validation_devis_separation_taches');
    }
};
