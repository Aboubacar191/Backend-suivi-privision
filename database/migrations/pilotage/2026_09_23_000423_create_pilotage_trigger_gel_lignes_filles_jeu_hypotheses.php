<?php

// ADR-L6-05 — FAMILLE 2 DU GEL DE L'AGREGAT (MySQL 8).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLES = [
        'pilotage_hypothese_ligne' => 'trg_hypothese_ligne_gel',
        'pilotage_repartition_mensuelle' => 'trg_repartition_mensuelle_gel',
        'pilotage_repartition_commercial' => 'trg_repartition_commercial_gel',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table => $trigger) {
            DB::unprepared(<<<SQL
                CREATE TRIGGER {$trigger} BEFORE INSERT ON {$table}
                FOR EACH ROW
                BEGIN
                    DECLARE v_statut VARCHAR(20);
                    DECLARE v_msg VARCHAR(128);
                    SELECT statut INTO v_statut FROM pilotage_jeu_hypotheses WHERE id = NEW.jeu_id;
                    IF NOT (v_statut <=> 'brouillon') THEN
                        SET v_msg = LEFT(CONCAT('pilotage_jeu_fige: INSERT refuse sur {$table} du jeu ', NEW.jeu_id, ' (EF-P6.6, ADR-L6-04, statut ', COALESCE(v_statut, 'NULL'), ')'), 128);
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                    END IF;
                END
            SQL);

            DB::unprepared(<<<SQL
                CREATE TRIGGER {$trigger}_upd BEFORE UPDATE ON {$table}
                FOR EACH ROW
                BEGIN
                    DECLARE v_statut VARCHAR(20);
                    DECLARE v_msg VARCHAR(128);
                    SELECT statut INTO v_statut FROM pilotage_jeu_hypotheses WHERE id = NEW.jeu_id;
                    IF NOT (v_statut <=> 'brouillon') THEN
                        SET v_msg = LEFT(CONCAT('pilotage_jeu_fige: UPDATE refuse sur {$table} du jeu ', NEW.jeu_id, ' (EF-P6.6, ADR-L6-04, statut ', COALESCE(v_statut, 'NULL'), ')'), 128);
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                    END IF;
                END
            SQL);

            DB::unprepared(<<<SQL
                CREATE TRIGGER {$trigger}_del BEFORE DELETE ON {$table}
                FOR EACH ROW
                BEGIN
                    DECLARE v_statut VARCHAR(20);
                    DECLARE v_msg VARCHAR(128);
                    SELECT statut INTO v_statut FROM pilotage_jeu_hypotheses WHERE id = OLD.jeu_id;
                    IF NOT (v_statut <=> 'brouillon') THEN
                        SET v_msg = LEFT(CONCAT('pilotage_jeu_fige: DELETE refuse sur {$table} du jeu ', OLD.jeu_id, ' (EF-P6.6, ADR-L6-04, statut ', COALESCE(v_statut, 'NULL'), ')'), 128);
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                    END IF;
                END
            SQL);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table => $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}_del");
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}_upd");
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
    }
};
