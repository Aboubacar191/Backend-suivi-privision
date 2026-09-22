<?php

// ARCHI-L4 § modele_donnees « suivi.article » — docs/schema-donnees.md
// lignes 511-515. Catalogue de la filiale (EF-11.x, RG-30, RG-31).
//
// Nature Commerciale, malgre les apparences d'un referentiel : elle porte
// prix_revient et prix_plancher, c'est-a-dire la marge de la filiale. Un
// compte admin_groupe SEUL obtient l'ensemble vide, donc zero article, donc
// aucun acces aux prix de revient (docs/securite-droits.md ligne 118).
//
// AUCUNE SUPPRESSION PHYSIQUE (RG-30) : suivi.ligne_devis.article_id porte
// la provenance d'une ligne de devis emise. Retrait = actif a false. FK
// article_id en ON DELETE NO ACTION (voir migration ligne_devis).
//
// MONTANTS EN BIGINT FCFA ENTIERS, TAUX EN DECIMAL (regle 6 de CLAUDE.md,
// ADR-L4-01). Jamais un flottant, ni en base, ni en PHP, ni en JSON.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suivi.article', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->foreignId('categorie_solution_id')->constrained('core.categorie_solution');

            $table->string('reference', 40);
            $table->string('designation', 180);
            $table->text('description')->nullable();
            $table->string('type', 12);
            $table->string('unite', 20);

            $table->bigInteger('prix_ht'); // FCFA entier
            $table->decimal('taux_tva', 5, 2);
            $table->bigInteger('prix_plancher')->nullable();
            $table->decimal('remise_max', 5, 2)->nullable();
            $table->bigInteger('prix_revient')->nullable();

            $table->boolean('recurrent')->default(false);
            $table->string('periodicite', 8)->nullable();
            $table->smallInteger('duree_engagement_defaut')->nullable();

            $table->boolean('actif')->default(true);

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('categorie_solution_id');
            $table->index('created_by');
            $table->index('updated_by');
            $table->index('actif');
            $table->index('reference');
        });

        // « reference UNIQUE par filiale » (schema ligne 512).
        DB::statement('ALTER TABLE suivi.article ADD CONSTRAINT uq_article_filiale_reference
                       UNIQUE (filiale_id, reference)');

        DB::statement("ALTER TABLE suivi.article ADD CONSTRAINT chk_article_reference_non_vide
                       CHECK (btrim(reference) <> '')");

        DB::statement("ALTER TABLE suivi.article ADD CONSTRAINT chk_article_designation_non_vide
                       CHECK (btrim(designation) <> '')");

        DB::statement("ALTER TABLE suivi.article ADD CONSTRAINT chk_article_type
                       CHECK (type IN ('materiel','licence','service','abonnement'))");

        DB::statement("ALTER TABLE suivi.article ADD CONSTRAINT chk_article_periodicite
                       CHECK (periodicite IS NULL OR periodicite IN ('mensuel','annuel'))");

        // DERIVE — un article recurrent SANS periodicite est inexploitable
        // par RG-34 (total_recurrent_mensuel_ht) ; un article ponctuel AVEC
        // periodicite est une donnee contradictoire.
        DB::statement('ALTER TABLE suivi.article ADD CONSTRAINT chk_article_recurrent_periodicite
                       CHECK (recurrent = (periodicite IS NOT NULL))');

        DB::statement('ALTER TABLE suivi.article ADD CONSTRAINT chk_article_prix_ht_positif
                       CHECK (prix_ht >= 0)');

        DB::statement('ALTER TABLE suivi.article ADD CONSTRAINT chk_article_taux_tva
                       CHECK (taux_tva BETWEEN 0 AND 100)');

        DB::statement('ALTER TABLE suivi.article ADD CONSTRAINT chk_article_prix_plancher_positif
                       CHECK (prix_plancher IS NULL OR prix_plancher >= 0)');

        // DERIVE — un plancher superieur au prix catalogue declencherait
        // RG-31 sur chaque ligne vendue au prix catalogue, c'est-a-dire sur
        // le cas normal.
        DB::statement('ALTER TABLE suivi.article ADD CONSTRAINT chk_article_prix_plancher_sous_prix_ht
                       CHECK (prix_plancher IS NULL OR prix_plancher <= prix_ht)');

        DB::statement('ALTER TABLE suivi.article ADD CONSTRAINT chk_article_remise_max
                       CHECK (remise_max IS NULL OR remise_max BETWEEN 0 AND 100)');

        DB::statement('ALTER TABLE suivi.article ADD CONSTRAINT chk_article_prix_revient_positif
                       CHECK (prix_revient IS NULL OR prix_revient >= 0)');

        DB::statement('ALTER TABLE suivi.article ADD CONSTRAINT chk_article_duree_engagement_defaut
                       CHECK (duree_engagement_defaut IS NULL OR duree_engagement_defaut > 0)');

        // DERIVE — acces reel du selecteur d'articles a la saisie d'un
        // devis, qui ne propose jamais un article retire. Reste petit quand
        // le catalogue vieillit.
        DB::statement('CREATE INDEX ix_article_filiale_designation_actif
                       ON suivi.article (filiale_id, designation)
                       WHERE actif');
    }

    public function down(): void
    {
        Schema::dropIfExists('suivi.article');
    }
};
