<?php

// ADR-L6-02 — RG-P14 : « un seul jeu d'hypotheses est actif par filiale et
// par periode ; les periodes actives ne peuvent pas se chevaucher ». Cette
// garantie est portee EN BASE par une contrainte d'exclusion sur
// pilotage.jeu_hypotheses (migration suivante,
// 2026_09_23_000416_create_pilotage_jeu_hypotheses_table.php), qui exige
// l'extension PostgreSQL native btree_gist.
//
// SCHEMA public, JAMAIS core ni pilotage : le down() de la premiere
// migration de core fait DROP SCHEMA core CASCADE et emporterait
// l'extension ; une installation « CRM seul » n'a pas le schema pilotage.
// Meme raisonnement qu'ADR-L1-02 pour les tables d'infrastructure : public
// existe toujours, sans migration ni script.
//
// MESUREE disponible en version 1.7 et `trusted` le 23/09/2026 : creable
// par le role applicatif crm_pilocom SANS superutilisateur.
//
// SEULE EXCEPTION au seuil ecritures_de_pilotage_dans_une_table_core = 0 :
// cette migration ne cree ni table ni colonne et ne touche pas le schema
// core (ARCHI-L6 § seuils_qualite).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
    }

    public function down(): void
    {
        DB::statement('DROP EXTENSION IF EXISTS btree_gist');
    }
};
