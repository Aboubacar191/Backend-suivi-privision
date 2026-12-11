<?php

// ARCHI-L3 § modele_donnees « suivi_affectation_compte » —
// docs/schema-donnees.md lignes 439-444. Table maitresse du portefeuille de
// comptes (EF-5.x). Nature Commerciale. RG-27, RG-28.
//
// PREMIERE table du schema suivi (L3). Ordre impose par ARCHI-L3
// conventions.premiere_migration_du_schema_suivi : affectation_compte ->
// demande_attribution -> spectre_decision -> spectre_piste ->
// solution_existante -> action_suivi.
//
// AUCUNE SUPPRESSION PHYSIQUE (RG-22) : une reaffectation cloture la ligne en
// statut 'reaffectee' et en cree une nouvelle. Aucune route DELETE, aucun
// SoftDeletes, aucune FK ON DELETE CASCADE ou SET NULL vers core_tiers.
//
// AUCUNE FK vers le schema pilotage : le portefeuille est une notion du CRM.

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
        Schema::create('suivi_affectation_compte', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->foreignId('tiers_id')->constrained('core_tiers');
            $table->foreignId('commercial_id')->constrained('core_utilisateur');
            $table->foreignId('affecte_par')->constrained('core_utilisateur');

            // RG-28 : objectif et echeance obligatoires des l'ouverture,
            // aucun chemin de creation legitime sans eux (contrairement aux
            // cinq champs de facturation d'ADR-L2-04, exemptes pour l'import
            // initial). Le CHECK de non-vacuite est pose plus bas.
            $table->text('objectif');
            $table->bigInteger('montant_potentiel')->nullable(); // FCFA entier (CLAUDE.md regle 6)
            $table->date('echeance'); // RG-28

            $table->string('priorite', 10)->default('normale');
            $table->text('consignes')->nullable();

            $table->string('statut', 20)->default('affectee');
            $table->string('motif_cloture', 255)->nullable();
            $table->timestampTz('cloture_at')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('tiers_id');
            $table->index('commercial_id');
            $table->index('affecte_par');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement("ALTER TABLE suivi_affectation_compte ADD CONSTRAINT chk_affectation_compte_objectif
                       CHECK (TRIM(objectif) <> '')");

        DB::statement("ALTER TABLE suivi_affectation_compte ADD CONSTRAINT chk_affectation_compte_priorite
                       CHECK (priorite IN ('basse','normale','haute'))");

        DB::statement("ALTER TABLE suivi_affectation_compte ADD CONSTRAINT chk_affectation_compte_statut
                       CHECK (statut IN ('affectee','en_prospection','piste_ouverte','cloturee_succes','cloturee_sans_suite','reaffectee'))");

        // Une cloture a toujours sa date, une ligne active n'en a jamais.
        DB::statement("ALTER TABLE suivi_affectation_compte ADD CONSTRAINT chk_affectation_compte_cloture_at
                       CHECK ((statut IN ('cloturee_succes','cloturee_sans_suite','reaffectee')) = (cloture_at IS NOT NULL))");

        // RG-27 — invariant central de la table : un seul titulaire ACTIF par
        // tiers. Les trois statuts actifs sont 'affectee', 'en_prospection',
        // 'piste_ouverte' ; les statuts prefixes 'cloturee_' plus
        // 'reaffectee' sont terminaux.
        // Deploiement 2026-12-11 (MariaDB n'a pas la syntaxe d'index fonctionnel de MySQL 8).
        $this->creerIndexUniqueFonctionnel('suivi_affectation_compte', 'uq_affectation_compte_titulaire_actif', [
            ['expr' => "CASE WHEN statut IN ('affectee','en_prospection','piste_ouverte') THEN tiers_id END", 'nom' => 'tiers_id_titulaire_actif', 'type' => 'unsignedBigInteger'],
        ]);

        // GET /suivi/affectations?commercial_id&statut et GET
        // /suivi/portefeuilles/charge (docs/api.md lignes 83 et 88).
        DB::statement('CREATE INDEX ix_affectation_compte_filiale_commercial_statut
                       ON suivi_affectation_compte (filiale_id, commercial_id, statut)');
    }

    public function down(): void
    {
        Schema::dropIfExists('suivi_affectation_compte');
    }
};
