<?php

// ADR-L6-05 — FAMILLE 4 DU GEL DE L'AGREGAT. Trigger trg_suivi_periode_gel,
// BEFORE INSERT OR UPDATE OR DELETE sur pilotage.suivi_periode : refuse
// TOUT DELETE sans condition (cette table est en UPSERT SEUL), et refuse
// INSERT et UPDATE lorsque le jeu parent est en statut 'archive'. Une
// periode archivee ne voit plus son realise bouger : c'est ce qui la rend
// opposable (ET-P04).
//
// Violation -> le service (mission separee) traduit en 409 code
// 'periode_archivee', jamais un 500.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION pilotage.trg_suivi_periode_gel() RETURNS trigger AS $$
            DECLARE
                v_statut varchar;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'pilotage_periode_archivee: suppression refusee sur suivi_periode % (RG-P20, table en upsert seul)', OLD.id;
                END IF;

                SELECT statut INTO v_statut FROM pilotage.jeu_hypotheses WHERE id = NEW.jeu_id;

                IF v_statut = 'archive' THEN
                    RAISE EXCEPTION 'pilotage_periode_archivee: % refuse sur suivi_periode du jeu % (ET-P04, ADR-L6-05, jeu archive)', TG_OP, NEW.jeu_id;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
        SQL);

        DB::statement('CREATE TRIGGER trg_suivi_periode_gel
                       BEFORE INSERT OR UPDATE OR DELETE ON pilotage.suivi_periode
                       FOR EACH ROW EXECUTE FUNCTION pilotage.trg_suivi_periode_gel()');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS trg_suivi_periode_gel ON pilotage.suivi_periode');
        DB::statement('DROP FUNCTION IF EXISTS pilotage.trg_suivi_periode_gel()');
    }
};
