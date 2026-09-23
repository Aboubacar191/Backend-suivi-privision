<?php

// ADR-L6-05 — FAMILLE 1 DU GEL DE L'AGREGAT. Trigger trg_jeu_hypotheses_gel,
// BEFORE UPDATE sur pilotage.jeu_hypotheses : des que l'ANCIEN statut n'est
// plus 'brouillon', refuse toute modification de libelle, date_debut,
// date_fin, objectif_ca, taux_closing, taux_piste_offre,
// rdv_moyens_par_offre, scenario et revision_de_id.
//
// Restent modifiables : statut, valide_par, valide_at, updated_by,
// updated_at — LE GEL EST PAR COLONNE, PAS PAR LIGNE, meme forme
// qu'ADR-L5-02 sur entree_pipeline. C'est EF-P6.6 (« verrouiller un jeu
// active ») rendu impossible a contourner.
//
// Violation -> le service (mission separee) traduit en 409 code
// 'jeu_fige', jamais un 500.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION pilotage.trg_jeu_hypotheses_gel() RETURNS trigger AS $$
            BEGIN
                IF OLD.statut <> 'brouillon' THEN
                    IF NEW.libelle IS DISTINCT FROM OLD.libelle
                        OR NEW.date_debut IS DISTINCT FROM OLD.date_debut
                        OR NEW.date_fin IS DISTINCT FROM OLD.date_fin
                        OR NEW.objectif_ca IS DISTINCT FROM OLD.objectif_ca
                        OR NEW.taux_closing IS DISTINCT FROM OLD.taux_closing
                        OR NEW.taux_piste_offre IS DISTINCT FROM OLD.taux_piste_offre
                        OR NEW.rdv_moyens_par_offre IS DISTINCT FROM OLD.rdv_moyens_par_offre
                        OR NEW.scenario IS DISTINCT FROM OLD.scenario
                        OR NEW.revision_de_id IS DISTINCT FROM OLD.revision_de_id
                    THEN
                        RAISE EXCEPTION 'pilotage_jeu_fige: colonne gelee de jeu_hypotheses % modifiee (EF-P6.6, statut %)', OLD.id, OLD.statut;
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
        SQL);

        DB::statement('CREATE TRIGGER trg_jeu_hypotheses_gel
                       BEFORE UPDATE ON pilotage.jeu_hypotheses
                       FOR EACH ROW EXECUTE FUNCTION pilotage.trg_jeu_hypotheses_gel()');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS trg_jeu_hypotheses_gel ON pilotage.jeu_hypotheses');
        DB::statement('DROP FUNCTION IF EXISTS pilotage.trg_jeu_hypotheses_gel()');
    }
};
