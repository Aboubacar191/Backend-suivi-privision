<?php

// ARCHI-L4 § modele_donnees « suivi_texte_type » — docs/schema-donnees.md
// ligne 527-528. Textes reutilisables d'une filiale, adresses par cle.
//
// Nature Structure (ADR-L4-08), pour la meme raison que modele_devis : ce
// sont des textes d'edition, pas des donnees commerciales.
//
// AUCUNE LISTE BLANCHE DE CLES, contrairement a core_parametre_filiale : un
// parametre est LU PAR DU CODE, qui doit connaitre la cle ; un texte type
// est LU PAR UN UTILISATEUR, qui la choisit.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suivi_texte_type', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core_filiale');

            $table->string('cle', 60);
            $table->text('contenu');

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('created_by');
            $table->index('updated_by');
            $table->index('cle');
        });

        DB::statement('ALTER TABLE suivi_texte_type ADD CONSTRAINT uq_texte_type_filiale_cle
                       UNIQUE (filiale_id, cle)');

        // Deploiement 2026-12-11 : REGEXP_LIKE() est une fonction MySQL 8,
        // refusee par MariaDB dans une clause CHECK (erreur 1901). L'operateur
        // REGEXP est, lui, supporte nativement par les deux SGBD.
        DB::statement("ALTER TABLE suivi_texte_type ADD CONSTRAINT chk_texte_type_cle_format
                       CHECK (cle REGEXP '^[a-z0-9_]+$')");

        DB::statement("ALTER TABLE suivi_texte_type ADD CONSTRAINT chk_texte_type_contenu_non_vide
                       CHECK (TRIM(contenu) <> '')");
    }

    public function down(): void
    {
        Schema::dropIfExists('suivi_texte_type');
    }
};
