<?php

// Demande directe (hors maquette) : ecran 91 « Parametrage de la filiale ›
// Fonctions decisionnelles » affiche deja un code court a cote du libelle
// complet dans la maquette (capture d'ecrans/zenys-crm/maquettes_crm_par_role/
// .../91__parametrage-fonctions-decisionnelles.html : PCA, DG, DF, DSI, DT,
// DCM, DAL, DRH) sans que la colonne existe en base. Elle est ajoutee ici.
//
// NULLABLE ET SANS BACKFILL, DELIBEREMENT : aucun seeder ne peuple
// core_fonction_decisionnelle aujourd'hui (database/seeders/RolesSeeder.php
// ne cree ni filiale ni referentiel), donc aucune donnee de demo fiable
// n'existe pour deviner la bonne abreviation de chaque ligne deja creee par
// un client. Inventer un code reviendrait a fabriquer une donnee metier non
// verifiee. Le champ reste a NULL tant qu'un administrateur ne le saisit pas
// via l'ecran 91 (PATCH /referentiels/fonctions-decisionnelles/{id}).
//
// CLAUDE.md regle 5 : la migration de creation de la table
// (2026_09_15_000021) ne se modifie pas, celle-ci est NOUVELLE.
//
// UNICITE (filiale_id, code) : AJOUTEE, par symetrie avec
// uq_fonction_decisionnelle_filiale_libelle (meme migration de creation,
// ligne 36) — deux fonctions decisionnelles portant le meme code dans une
// seule filiale seraient une confusion operationnelle sur l'ecran 91. Index
// PARTIEL (WHERE code IS NOT NULL) : PostgreSQL traite deja chaque NULL comme
// distinct des autres dans un index unique classique, mais la clause WHERE
// rend cette intention EXPLICITE pour le prochain lecteur plutot que de
// reposer sur un comportement implicite du moteur. Elle n'impose PAS NOT
// NULL : plusieurs lignes peuvent rester a NULL simultanement.

use Database\Migrations\Concerns\IndexFonctionnelCompatibleMariaDb;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    use IndexFonctionnelCompatibleMariaDb;

    public function up(): void
    {
        Schema::table('core_fonction_decisionnelle', function (Blueprint $table) {
            $table->string('code', 10)->nullable()->after('libelle');
        });

        // Deploiement 2026-12-11 (MariaDB n'a pas la syntaxe d'index fonctionnel de MySQL 8).
        $this->creerIndexUniqueFonctionnel('core_fonction_decisionnelle', 'uq_fonction_decisionnelle_filiale_code', [
            ['expr' => 'CASE WHEN code IS NOT NULL THEN filiale_id END', 'nom' => 'filiale_id_code', 'type' => 'unsignedBigInteger'],
            ['expr' => 'lower(code)', 'nom' => 'code_min', 'type' => 'string:10'],
        ]);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX uq_fonction_decisionnelle_filiale_code ON core_fonction_decisionnelle');

        Schema::table('core_fonction_decisionnelle', function (Blueprint $table) {
            $table->dropColumn('code');

            if ($this->estMariaDb()) {
                $table->dropColumn(['filiale_id_code', 'code_min']);
            }
        });
    }
};
