<?php

// ARCHI-L4 ADR-L4-04 — RG-31, docs/securite-droits.md ligne 119 : « un
// valideur ne peut pas valider un devis dont il est l'auteur ». TROIS
// FILETS voulus (base, Policy, service) ; celui-ci est le filet de base,
// suivi.validation_devis, BEFORE INSERT OR UPDATE : refuse si
// NEW.valideur_id = core.devis.created_by.
//
// LIMITE ECRITE (ADR-L4-04) : un devis dont created_by est NULL echappe a
// ce trigger, faute de valeur a comparer. Le service (mission separee)
// refuse alors la soumission d'un devis sans auteur
// ('devis_sans_auteur', 409).
//
// Leve avec ERRCODE 'integrity_constraint_violation' (SQLSTATE 23000).
// TRADUCTION IMPOSEE cote service : 403 'valideur_est_l_auteur' — un 403 et
// non un 409, ce n'est pas l'etat du devis qui interdit, c'est l'identite
// de l'appelant.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION suivi.trg_validation_devis_separation_taches() RETURNS trigger AS $$
            DECLARE
                v_auteur bigint;
            BEGIN
                IF NEW.valideur_id IS NOT NULL THEN
                    SELECT created_by INTO v_auteur FROM core.devis WHERE id = NEW.devis_id;

                    IF v_auteur IS NOT NULL AND NEW.valideur_id = v_auteur THEN
                        RAISE EXCEPTION 'RG-31 : le valideur % ne peut pas etre l auteur du devis %',
                            NEW.valideur_id, NEW.devis_id
                            USING ERRCODE = '23000';
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
        SQL);

        DB::statement('CREATE TRIGGER trg_validation_devis_separation_taches
                       BEFORE INSERT OR UPDATE ON suivi.validation_devis
                       FOR EACH ROW EXECUTE FUNCTION suivi.trg_validation_devis_separation_taches()');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS trg_validation_devis_separation_taches ON suivi.validation_devis');
        DB::statement('DROP FUNCTION IF EXISTS suivi.trg_validation_devis_separation_taches()');
    }
};
