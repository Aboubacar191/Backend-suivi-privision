<?php

// ARCHI-L4 ADR-L4-05 — RG-33 : un devis valide ou emis n'est plus
// modifiable. DEUX triggers, TOUS DEUX SUR DES TABLES DU SCHEMA suivi :
// AUCUN trigger n'est pose sur core.devis, ce qui reviendrait a modifier un
// objet de core depuis suivi (frontiere de modules).
//
// (1) suivi.ligne_devis, BEFORE INSERT OR UPDATE OR DELETE : refuse si le
//     statut du devis parent n'est ni 'brouillon' ni 'en_validation'. Le
//     statut est lu sur COALESCE(NEW.devis_id, OLD.devis_id), de sorte que
//     le DELETE est couvert comme l'INSERT et l'UPDATE.
// (2) suivi.validation_devis, BEFORE UPDATE OR DELETE : une decision prise
//     (decide_at IS NOT NULL) ne se reecrit pas ; une ligne de validation ne
//     se supprime jamais, sans exception.
//
// Tous deux levent avec ERRCODE 'integrity_constraint_violation'
// (SQLSTATE 23000) et un message citant RG-33, pour que la trace
// d'exploitation nomme la regle violee. TRADUCTION IMPOSEE cote service
// (mission separee) : SQLSTATE 23000 -> 409 avec code metier
// 'devis_non_modifiable' ou 'validation_deja_decidee'. Un trigger qui
// produirait un 500 serait un defaut, pas une protection.
//
// MESURE le 17/09/2026 (ARCHI-L4 ADR-L4-05, contraintes_perf) : INSERT,
// UPDATE et DELETE refuses sur un devis 'emis', autorises sur un
// 'brouillon', y compris sur des lignes anterieures au changement de
// statut.
//
// PREUVE EXIGEE PAR LA MISSION : tenter l'ecriture interdite EN SQL DIRECT
// et attendre le refus — un trigger non teste est un trigger qu'on croit
// poser (voir tests d'architecture, mission separee).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // (1) suivi.ligne_devis — RG-33 par les lignes.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION suivi.trg_ligne_devis_immuable() RETURNS trigger AS $$
            DECLARE
                v_statut varchar;
            BEGIN
                SELECT statut INTO v_statut
                  FROM core.devis
                 WHERE id = COALESCE(NEW.devis_id, OLD.devis_id);

                IF v_statut IS NULL OR v_statut NOT IN ('brouillon', 'en_validation') THEN
                    RAISE EXCEPTION 'RG-33 : ligne_devis % non modifiable (devis % au statut %)',
                        COALESCE(NEW.id, OLD.id), COALESCE(NEW.devis_id, OLD.devis_id), v_statut
                        USING ERRCODE = '23000';
                END IF;

                RETURN COALESCE(NEW, OLD);
            END;
            $$ LANGUAGE plpgsql;
        SQL);

        DB::statement('CREATE TRIGGER trg_ligne_devis_immuable
                       BEFORE INSERT OR UPDATE OR DELETE ON suivi.ligne_devis
                       FOR EACH ROW EXECUTE FUNCTION suivi.trg_ligne_devis_immuable()');

        // (2) suivi.validation_devis — RG-33 sur la trace de decision.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION suivi.trg_validation_devis_immuable() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'RG-33 : validation_devis % ne peut pas etre supprimee', OLD.id
                        USING ERRCODE = '23000';
                END IF;

                IF OLD.decide_at IS NOT NULL THEN
                    RAISE EXCEPTION 'RG-33 : validation_devis % deja decidee, non modifiable', OLD.id
                        USING ERRCODE = '23000';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
        SQL);

        DB::statement('CREATE TRIGGER trg_validation_devis_immuable
                       BEFORE UPDATE OR DELETE ON suivi.validation_devis
                       FOR EACH ROW EXECUTE FUNCTION suivi.trg_validation_devis_immuable()');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS trg_validation_devis_immuable ON suivi.validation_devis');
        DB::statement('DROP FUNCTION IF EXISTS suivi.trg_validation_devis_immuable()');

        DB::statement('DROP TRIGGER IF EXISTS trg_ligne_devis_immuable ON suivi.ligne_devis');
        DB::statement('DROP FUNCTION IF EXISTS suivi.trg_ligne_devis_immuable()');
    }
};
