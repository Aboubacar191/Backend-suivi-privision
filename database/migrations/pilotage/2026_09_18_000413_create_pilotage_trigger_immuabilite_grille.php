<?php

// ADR-L5-03 — IMMUABILITE DE LA VERSION DE GRILLE ACTIVEE. Meme patron que
// 2026_09_18_000412 pour pilotage.bareme_entree/etape_bareme, applique a
// pilotage.grille_scoring (en-tete), pilotage.critere_scoring (fille de
// niveau 1) et pilotage.option_critere (fille de niveau 2, via
// critere_scoring). EF-P4.3 exige que les evaluations passees restent
// attachees a la version utilisee : une grille modifiable apres coup
// rendrait FAUX le score_min d'une evaluation deja enregistree.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // pilotage.grille_scoring — l'en-tete de version.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION pilotage.trg_grille_scoring_immuable() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.statut <> 'brouillon' THEN
                        RAISE EXCEPTION 'pilotage_version_figee: grille_scoring % (statut %) ne peut pas etre supprimee', OLD.id, OLD.statut;
                    END IF;

                    RETURN OLD;
                END IF;

                IF OLD.statut = 'brouillon' THEN
                    RETURN NEW;
                END IF;

                IF OLD.statut = 'actif'
                    AND NEW.statut = 'archive'
                    AND NEW.filiale_id IS NOT DISTINCT FROM OLD.filiale_id
                    AND NEW.auteur_id IS NOT DISTINCT FROM OLD.auteur_id
                    AND NEW.version IS NOT DISTINCT FROM OLD.version
                    AND NEW.date_effet IS NOT DISTINCT FROM OLD.date_effet
                    AND NEW.score_min IS NOT DISTINCT FROM OLD.score_min
                    AND NEW.created_by IS NOT DISTINCT FROM OLD.created_by
                    AND NEW.created_at IS NOT DISTINCT FROM OLD.created_at
                THEN
                    RETURN NEW;
                END IF;

                RAISE EXCEPTION 'pilotage_version_figee: grille_scoring % (statut %) est immuable', OLD.id, OLD.statut;
            END;
            $$ LANGUAGE plpgsql;
        SQL);

        DB::statement('CREATE TRIGGER trg_grille_scoring_immuable
                       BEFORE UPDATE OR DELETE ON pilotage.grille_scoring
                       FOR EACH ROW EXECUTE FUNCTION pilotage.trg_grille_scoring_immuable()');

        // pilotage.critere_scoring — fille de niveau 1.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION pilotage.trg_critere_scoring_immuable() RETURNS trigger AS $$
            DECLARE
                v_statut varchar;
            BEGIN
                SELECT statut INTO v_statut FROM pilotage.grille_scoring WHERE id = OLD.grille_id;

                IF v_statut = 'brouillon' THEN
                    RETURN COALESCE(NEW, OLD);
                END IF;

                RAISE EXCEPTION 'pilotage_version_figee: critere_scoring % appartient a une grille non brouillon (statut %)', OLD.id, v_statut;
            END;
            $$ LANGUAGE plpgsql;
        SQL);

        DB::statement('CREATE TRIGGER trg_critere_scoring_immuable
                       BEFORE UPDATE OR DELETE ON pilotage.critere_scoring
                       FOR EACH ROW EXECUTE FUNCTION pilotage.trg_critere_scoring_immuable()');

        // pilotage.option_critere — fille de niveau 2, via critere_scoring.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION pilotage.trg_option_critere_immuable() RETURNS trigger AS $$
            DECLARE
                v_statut varchar;
            BEGIN
                SELECT g.statut INTO v_statut
                FROM pilotage.critere_scoring c
                JOIN pilotage.grille_scoring g ON g.id = c.grille_id
                WHERE c.id = OLD.critere_id;

                IF v_statut = 'brouillon' THEN
                    RETURN COALESCE(NEW, OLD);
                END IF;

                RAISE EXCEPTION 'pilotage_version_figee: option_critere % appartient a une grille non brouillon (statut %)', OLD.id, v_statut;
            END;
            $$ LANGUAGE plpgsql;
        SQL);

        DB::statement('CREATE TRIGGER trg_option_critere_immuable
                       BEFORE UPDATE OR DELETE ON pilotage.option_critere
                       FOR EACH ROW EXECUTE FUNCTION pilotage.trg_option_critere_immuable()');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS trg_option_critere_immuable ON pilotage.option_critere');
        DB::statement('DROP FUNCTION IF EXISTS pilotage.trg_option_critere_immuable()');

        DB::statement('DROP TRIGGER IF EXISTS trg_critere_scoring_immuable ON pilotage.critere_scoring');
        DB::statement('DROP FUNCTION IF EXISTS pilotage.trg_critere_scoring_immuable()');

        DB::statement('DROP TRIGGER IF EXISTS trg_grille_scoring_immuable ON pilotage.grille_scoring');
        DB::statement('DROP FUNCTION IF EXISTS pilotage.trg_grille_scoring_immuable()');
    }
};
