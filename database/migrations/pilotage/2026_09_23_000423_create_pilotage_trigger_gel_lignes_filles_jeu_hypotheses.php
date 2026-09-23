<?php

// ADR-L6-05 — FAMILLE 2 DU GEL DE L'AGREGAT. Trois triggers,
// trg_hypothese_ligne_gel, trg_repartition_mensuelle_gel et
// trg_repartition_commercial_gel, BEFORE INSERT OR UPDATE OR DELETE sur les
// trois tables filles de pilotage.jeu_hypotheses : refusent TOUTE operation
// lorsque le jeu parent n'est PAS en statut 'brouillon'.
//
// C'est ce qui rend vraie l'unique derogation de suppression d'ADR-L6-04
// (Pilotage\Services\AgregatJeuHypotheses, mission separee) SANS avoir a
// faire confiance au service : le trigger borne QUAND, le grep du seuil
// fichiers_de_pilotage_autorises_a_supprimer borne QUI.
//
// LES TROIS TRIGGERS PARTAGENT UNE SEULE FONCTION (meme regle, meme
// condition, un seul endroit a corriger) : chaque table porte jeu_id, la
// fonction generique lit NEW.jeu_id ou OLD.jeu_id selon l'operation.
//
// Violation -> le service (mission separee) traduit en 409 code
// 'jeu_fige', jamais un 500 — meme code que la famille 1, la cause metier
// est identique (le jeu n'est plus modifiable).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLES = [
        'hypothese_ligne' => 'trg_hypothese_ligne_gel',
        'repartition_mensuelle' => 'trg_repartition_mensuelle_gel',
        'repartition_commercial' => 'trg_repartition_commercial_gel',
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION pilotage.trg_ligne_fille_jeu_hypotheses_gel() RETURNS trigger AS $$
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

                IF v_statut IS DISTINCT FROM 'brouillon' THEN
                    RAISE EXCEPTION 'pilotage_jeu_fige: % refuse sur % du jeu % (EF-P6.6, ADR-L6-04, statut %)', TG_OP, TG_TABLE_NAME, v_jeu_id, v_statut;
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
        SQL);

        foreach (self::TABLES as $table => $trigger) {
            DB::statement("CREATE TRIGGER {$trigger}
                           BEFORE INSERT OR UPDATE OR DELETE ON pilotage.{$table}
                           FOR EACH ROW EXECUTE FUNCTION pilotage.trg_ligne_fille_jeu_hypotheses_gel()");
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table => $trigger) {
            DB::statement("DROP TRIGGER IF EXISTS {$trigger} ON pilotage.{$table}");
        }

        DB::statement('DROP FUNCTION IF EXISTS pilotage.trg_ligne_fille_jeu_hypotheses_gel()');
    }
};
