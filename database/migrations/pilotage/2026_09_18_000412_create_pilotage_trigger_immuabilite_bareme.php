<?php

// ADR-L5-03 — IMMUABILITE DE LA VERSION DE BARÈME ACTIVEE. « Des
// l'activation, l'en-tete et ses lignes filles sont immuables » : triggers
// BEFORE UPDATE/DELETE sur pilotage.bareme_entree et pilotage.etape_bareme,
// refusant toute ecriture des lors que le statut de l'en-tete n'est plus
// 'brouillon' — a la seule exception, sur l'en-tete, de la transition
// 'actif' -> 'archive' (et de updated_at/updated_by).
//
// C'est le SECOND PILIER du gel de RG-P04 (ADR-L5-02) : la valeur copiee
// dans pilotage.entree_pipeline et sa source ne peuvent plus diverger, une
// fois la version activee.
//
// Ce comportement vit en PL/pgSQL, hors de portee de Larastan et de Pint
// (ADR-L5-02, inconvenient assume). Violation -> le service (mission
// separee) traduit en 409, jamais un 500.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // pilotage.bareme_entree — l'en-tete de version.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION pilotage.trg_bareme_entree_immuable() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.statut <> 'brouillon' THEN
                        RAISE EXCEPTION 'pilotage_version_figee: bareme_entree % (statut %) ne peut pas etre supprime', OLD.id, OLD.statut;
                    END IF;

                    RETURN OLD;
                END IF;

                IF OLD.statut = 'brouillon' THEN
                    RETURN NEW;
                END IF;

                -- Seule transition autorisee sur une version non brouillon :
                -- 'actif' -> 'archive', sans autre changement que
                -- statut/updated_at/updated_by.
                IF OLD.statut = 'actif'
                    AND NEW.statut = 'archive'
                    AND NEW.filiale_id IS NOT DISTINCT FROM OLD.filiale_id
                    AND NEW.auteur_id IS NOT DISTINCT FROM OLD.auteur_id
                    AND NEW.version IS NOT DISTINCT FROM OLD.version
                    AND NEW.date_effet IS NOT DISTINCT FROM OLD.date_effet
                    AND NEW.created_by IS NOT DISTINCT FROM OLD.created_by
                    AND NEW.created_at IS NOT DISTINCT FROM OLD.created_at
                THEN
                    RETURN NEW;
                END IF;

                RAISE EXCEPTION 'pilotage_version_figee: bareme_entree % (statut %) est immuable', OLD.id, OLD.statut;
            END;
            $$ LANGUAGE plpgsql;
        SQL);

        DB::statement('CREATE TRIGGER trg_bareme_entree_immuable
                       BEFORE UPDATE OR DELETE ON pilotage.bareme_entree
                       FOR EACH ROW EXECUTE FUNCTION pilotage.trg_bareme_entree_immuable()');

        // pilotage.etape_bareme — ligne fille : immuable des que le barème
        // parent n'est plus en 'brouillon', SANS AUCUNE EXCEPTION (pas de
        // transition archive a porter ici).
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION pilotage.trg_etape_bareme_immuable() RETURNS trigger AS $$
            DECLARE
                v_statut varchar;
            BEGIN
                SELECT statut INTO v_statut FROM pilotage.bareme_entree WHERE id = OLD.bareme_id;

                IF v_statut = 'brouillon' THEN
                    RETURN COALESCE(NEW, OLD);
                END IF;

                RAISE EXCEPTION 'pilotage_version_figee: etape_bareme % appartient a un bareme non brouillon (statut %)', OLD.id, v_statut;
            END;
            $$ LANGUAGE plpgsql;
        SQL);

        DB::statement('CREATE TRIGGER trg_etape_bareme_immuable
                       BEFORE UPDATE OR DELETE ON pilotage.etape_bareme
                       FOR EACH ROW EXECUTE FUNCTION pilotage.trg_etape_bareme_immuable()');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS trg_etape_bareme_immuable ON pilotage.etape_bareme');
        DB::statement('DROP FUNCTION IF EXISTS pilotage.trg_etape_bareme_immuable()');

        DB::statement('DROP TRIGGER IF EXISTS trg_bareme_entree_immuable ON pilotage.bareme_entree');
        DB::statement('DROP FUNCTION IF EXISTS pilotage.trg_bareme_entree_immuable()');
    }
};
