<?php

// ADR-L6-05 — FAMILLE 3 DU GEL DE L'AGREGAT. Trigger trg_cascade_calculee_gel,
// BEFORE INSERT OR UPDATE OR DELETE sur pilotage.cascade_calculee : refuse
// toute operation lorsque le jeu parent est en statut 'actif' ou 'archive'.
// La cascade d'un jeu active est FIGEE AVEC LUI (ET-P04) ; elle est
// recalculee une derniere fois DANS la transaction d'activation, avant que
// le statut ne change (Pilotage\Services\EnregistrementCascade, mission
// separee).
//
// Violation -> le service traduit en 409 code 'cascade_figee', jamais un
// 500.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION pilotage.trg_cascade_calculee_gel() RETURNS trigger AS $$
            DECLARE
                v_jeu_id bigint;
                v_statut varchar;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    v_jeu_id := OLD.jeu_id;
                ELSE
                    v_jeu_id := NEW.jeu_id;
                END IF;

                SELECT statut INTO v_statut FROM pilotage.jeu_hypotheses WHERE id = v_jeu_id;

                IF v_statut IN ('actif', 'archive') THEN
                    RAISE EXCEPTION 'pilotage_cascade_figee: % refuse sur cascade_calculee du jeu % (ET-P04, ADR-L6-05, statut %)', TG_OP, v_jeu_id, v_statut;
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
        SQL);

        DB::statement('CREATE TRIGGER trg_cascade_calculee_gel
                       BEFORE INSERT OR UPDATE OR DELETE ON pilotage.cascade_calculee
                       FOR EACH ROW EXECUTE FUNCTION pilotage.trg_cascade_calculee_gel()');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS trg_cascade_calculee_gel ON pilotage.cascade_calculee');
        DB::statement('DROP FUNCTION IF EXISTS pilotage.trg_cascade_calculee_gel()');
    }
};
