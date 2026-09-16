<?php

// BUG-L1-05 (QA-L1, iteration 1) — API-L1.json (contrat gele) annonce des
// maxLength superieurs a ceux reellement crees en base sur quatre champs :
//   core.filiale.telephone       varchar(30) -> contrat maxLength=40
//   core.utilisateur.telephone   varchar(30) -> contrat maxLength=40
//   core.utilisateur.fonction    varchar(100) -> contrat maxLength=120
//   libelle des CINQ referentiels varchar(100) -> contrat maxLength=120
//     (core.origine_contact, core.fonction_decisionnelle,
//      core.categorie_solution, core.motif_perte, core.type_activite)
// Consequence mesuree par le QA : un client envoyant une valeur A LA
// LONGUEUR MAXIMALE ANNONCEE PAR LE CONTRAT recevait un 422 du FormRequest
// (qui calait deliberement sur la longueur de la base, donc sans 500 ni
// troncature). Le contrat etant gele et faisant foi (mission dev-backend,
// iteration 2), c'est la base qui est alignee dessus ici — CLAUDE.md regle 5,
// une migration appliquee ne se modifie pas, d'ou une migration NOUVELLE.
// Simple ALTER TYPE varchar(N) : aucune donnee existante ne peut depasser
// l'ancienne longueur, l'elargissement est donc non destructif et
// reversible (down() restaure les anciennes bornes).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE core.filiale ALTER COLUMN telephone TYPE varchar(40)');
        DB::statement('ALTER TABLE core.utilisateur ALTER COLUMN telephone TYPE varchar(40)');
        DB::statement('ALTER TABLE core.utilisateur ALTER COLUMN fonction TYPE varchar(120)');
        DB::statement('ALTER TABLE core.origine_contact ALTER COLUMN libelle TYPE varchar(120)');
        DB::statement('ALTER TABLE core.fonction_decisionnelle ALTER COLUMN libelle TYPE varchar(120)');
        DB::statement('ALTER TABLE core.categorie_solution ALTER COLUMN libelle TYPE varchar(120)');
        DB::statement('ALTER TABLE core.motif_perte ALTER COLUMN libelle TYPE varchar(120)');
        DB::statement('ALTER TABLE core.type_activite ALTER COLUMN libelle TYPE varchar(120)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE core.filiale ALTER COLUMN telephone TYPE varchar(30)');
        DB::statement('ALTER TABLE core.utilisateur ALTER COLUMN telephone TYPE varchar(30)');
        DB::statement('ALTER TABLE core.utilisateur ALTER COLUMN fonction TYPE varchar(100)');
        DB::statement('ALTER TABLE core.origine_contact ALTER COLUMN libelle TYPE varchar(100)');
        DB::statement('ALTER TABLE core.fonction_decisionnelle ALTER COLUMN libelle TYPE varchar(100)');
        DB::statement('ALTER TABLE core.categorie_solution ALTER COLUMN libelle TYPE varchar(100)');
        DB::statement('ALTER TABLE core.motif_perte ALTER COLUMN libelle TYPE varchar(100)');
        DB::statement('ALTER TABLE core.type_activite ALTER COLUMN libelle TYPE varchar(100)');
    }
};
