<?php

// ADR-L6-05 — FAMILLE 1 DU GEL DE L'AGREGAT (MySQL 8).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_jeu_hypotheses_gel BEFORE UPDATE ON pilotage_jeu_hypotheses
            FOR EACH ROW
            BEGIN
                DECLARE v_msg VARCHAR(128);
                IF OLD.statut <> 'brouillon' THEN
                    IF NOT (NEW.libelle <=> OLD.libelle)
                        OR NOT (NEW.date_debut <=> OLD.date_debut)
                        OR NOT (NEW.date_fin <=> OLD.date_fin)
                        OR NOT (NEW.objectif_ca <=> OLD.objectif_ca)
                        OR NOT (NEW.taux_closing <=> OLD.taux_closing)
                        OR NOT (NEW.taux_piste_offre <=> OLD.taux_piste_offre)
                        OR NOT (NEW.rdv_moyens_par_offre <=> OLD.rdv_moyens_par_offre)
                        OR NOT (NEW.scenario <=> OLD.scenario)
                        OR NOT (NEW.revision_de_id <=> OLD.revision_de_id)
                    THEN
                        SET v_msg = LEFT(CONCAT('pilotage_jeu_fige: colonne gelee de jeu_hypotheses ', OLD.id, ' modifiee (EF-P6.6, statut ', OLD.statut, ')'), 128);
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
                    END IF;
                END IF;
            END
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS trg_jeu_hypotheses_gel');
    }
};
