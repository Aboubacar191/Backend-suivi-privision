<?php

// ARCHI-L4 § modele_donnees « suivi.ligne_devis » — docs/schema-donnees.md
// lignes 517-521. Lignes d'un devis dont l'en-tete vit dans core.devis
// (livre en L2). L4 n'y ajoute ni colonne ni migration (regle 5 de
// CLAUDE.md).
//
// RG-30 EST GARANTI PAR TROIS COLONNES NOT NULL, PAS PAR UNE REGLE DE REVUE
// (ADR-L4-03) : designation, prix_unitaire_ht et taux_tva sont COPIEES du
// catalogue a la creation de la ligne. article_id est NULLABLE : une ligne
// libre n'a aucune source a relire, et une modification ulterieure du
// catalogue ne peut donc jamais atteindre un devis existant.
//
// total_ht est CALCULE ET PERSISTE par Suivi\Services\CalculDevis (RG-34,
// mission separee), jamais saisi : le serveur le recalcule systematiquement.
//
// RG-33 EST GARANTI PAR UN TRIGGER (voir migration 000330) : aucune
// ecriture possible des que le devis parent n'est ni 'brouillon' ni
// 'en_validation'.
//
// SUPPRESSION PHYSIQUE AUTORISEE ET BORNEE : le PUT des lignes d'un
// BROUILLON remplace l'ensemble et supprime physiquement les lignes
// retirees — lignes de composition d'un brouillon, pas des faits
// commerciaux (RG-22 nomme le DEVIS, jamais supprime). Des que le devis
// quitte brouillon/en_validation, le trigger interdit toute suppression.
//
// AUCUNE FK vers le schema pilotage : pilotage recoit les montants par les
// evenements DevisEmis et DevisAccepte (docs/architecture.md lignes 50-51).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suivi.ligne_devis', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->foreignId('devis_id')->constrained('core.devis');
            $table->foreignId('article_id')->nullable()->constrained('suivi.article')->noActionOnDelete();

            $table->string('section', 80)->nullable();
            $table->string('designation', 180);

            $table->decimal('quantite', 10, 2);
            $table->bigInteger('prix_unitaire_ht'); // FCFA entier, copie du catalogue (RG-30)
            $table->decimal('remise_pct', 5, 2)->default(0);
            $table->decimal('taux_tva', 5, 2); // copie du catalogue (RG-30)
            $table->bigInteger('total_ht'); // calcule par CalculDevis (RG-34), jamais saisi

            $table->smallInteger('ordre')->default(0);

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('devis_id');
            $table->index('article_id');
            $table->index('created_by');
            $table->index('updated_by');
            $table->index('ordre');
        });

        DB::statement("ALTER TABLE suivi.ligne_devis ADD CONSTRAINT chk_ligne_devis_designation_non_vide
                       CHECK (btrim(designation) <> '')");

        DB::statement('ALTER TABLE suivi.ligne_devis ADD CONSTRAINT chk_ligne_devis_quantite
                       CHECK (quantite > 0)');

        DB::statement('ALTER TABLE suivi.ligne_devis ADD CONSTRAINT chk_ligne_devis_prix_unitaire_ht
                       CHECK (prix_unitaire_ht >= 0)');

        DB::statement('ALTER TABLE suivi.ligne_devis ADD CONSTRAINT chk_ligne_devis_remise_pct
                       CHECK (remise_pct BETWEEN 0 AND 100)');

        DB::statement('ALTER TABLE suivi.ligne_devis ADD CONSTRAINT chk_ligne_devis_taux_tva
                       CHECK (taux_tva BETWEEN 0 AND 100)');

        DB::statement('ALTER TABLE suivi.ligne_devis ADD CONSTRAINT chk_ligne_devis_total_ht
                       CHECK (total_ht >= 0)');

        DB::statement('ALTER TABLE suivi.ligne_devis ADD CONSTRAINT chk_ligne_devis_ordre
                       CHECK (ordre >= 0)');

        // DERIVE — acces unique de la table : « toutes les lignes d'un
        // devis, dans l'ordre ». Porte la lecture, le recalcul RG-34 et la
        // generation du PDF.
        DB::statement('CREATE INDEX ix_ligne_devis_devis_ordre ON suivi.ligne_devis (devis_id, ordre)');
    }

    public function down(): void
    {
        Schema::dropIfExists('suivi.ligne_devis');
    }
};
