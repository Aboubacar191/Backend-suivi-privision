<?php

// ARCHI-L5 § modele_donnees « pilotage_ligne_offre » —
// docs/schema-donnees.md lignes 535-536. EF-P2.1, EF-P2.4, RG-P02.
// Referentiel de filiale, nature Commerciale (ARCHI-L5 conventions
// .nature_de_cloisonnement_des_onze_tables_de_L5 : un barème est une regle
// commerciale, pas une donnee d'administration — admin_groupe porte un
// tiret sur cette table, matrice CDC Pilocom § 9).
//
// PREMIERE table du schema pilotage (L5). Ordre impose par ARCHI-L5
// conventions.premiere_migration_du_schema_pilotage : ligne_offre ->
// ligne_offre_categorie -> bareme_entree -> etape_bareme -> grille_scoring
// -> critere_scoring -> option_critere -> entree_pipeline -> evaluation ->
// detail_evaluation -> probabilite_historique, puis les migrations de
// triggers.
//
// EF-P2.4 — AUCUNE SUPPRESSION PHYSIQUE : une ligne d'offre utilisee se
// DESACTIVE (actif = false). Aucune route DELETE, aucun SoftDeletes, aucune
// FK ON DELETE CASCADE/SET NULL vers cette table.
//
// AUCUNE FK vers le schema suivi.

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
        Schema::create('pilotage_ligne_offre', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filiale_id')->constrained('core_filiale');

            $table->string('libelle', 120);
            $table->text('description')->nullable();
            $table->smallInteger('ordre')->default(0);
            $table->boolean('actif')->default(true);

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement("ALTER TABLE pilotage_ligne_offre ADD CONSTRAINT chk_ligne_offre_libelle
                       CHECK (TRIM(libelle) <> '')");

        // Deux lignes d'offre homonymes dans une filiale rendent toute
        // repartition de cascade (L6) ininterpretable. Insensible a la
        // casse et aux espaces de bord, comme les referentiels de core.
        // Deploiement 2026-12-11 (MariaDB n'a pas la syntaxe d'index fonctionnel de MySQL 8).
        $this->creerIndexUniqueFonctionnel('pilotage_ligne_offre', 'uq_ligne_offre_libelle', [
            'filiale_id',
            ['expr' => 'LOWER(TRIM(libelle))', 'nom' => 'libelle_min', 'type' => 'string:120'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('pilotage_ligne_offre');
    }
};
