<?php

// ARCHI-L4 § modele_donnees « core_parametre_filiale » —
// docs/schema-donnees.md lignes 123-178. Bloc [A MIGRER], VALIDE MOA le
// 14/09/2026. L4 est le PREMIER lot qui en a besoin (seuil_validation_devis_
// niveau_1 et _2, RG-31) : il migre la table EN ENTIER, avec sa liste
// blanche complete de 13 cles — y compris celles de core et de pilotage,
// qui n'ont pas de sens migrees par morceaux (ADR-L0-09).
//
// Nature Structure : le parametrage d'une filiale est administre par son DG
// et par l'admin groupe (ARCHI-L4 ADR-L4-08). RESERVE ECRITE : les deux
// seuils de RG-31 sont des montants, donc une information sur la taille des
// affaires de la filiale — retenu Structure malgre cela, l'alternative
// interdirait a l'admin groupe d'ouvrir une filiale en saisissant ses seuils
// (AMB-L4-06, a confirmer par la MOA).
//
// AUCUN DEFAUT EN BASE : ni DEFAULT sur la colonne valeur, ni seed. Les
// defauts documentes pour onze des treize cles sont appliques par le CODE
// qui lit le parametre (Suivi\Services\ParametreFiliale, mission separee) ;
// les deux seuils de RG-31 n'en ont aucun et leur absence fait lever une
// exception metier, jamais un defaut suppose.
//
// AUCUNE FK vers le schema pilotage malgre les quatre cles de module
// 'pilotage' : la colonne module est une chaine contrainte, pas une
// reference (ADR-L0-09).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_parametre_filiale', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core_filiale');

            $table->string('cle', 60);
            $table->string('valeur', 255);
            $table->string('type', 10);
            $table->string('module', 10)->default('core');

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('created_by');
            $table->index('updated_by');
            $table->index('cle');
        });

        DB::statement('ALTER TABLE core_parametre_filiale ADD CONSTRAINT uq_parametre_filiale_cle
                       UNIQUE (filiale_id, cle)');

        DB::statement("ALTER TABLE core_parametre_filiale ADD CONSTRAINT chk_parametre_filiale_cle
                       CHECK (cle IN (
                           'delai_modification_activite_heures',
                           'delai_piste_dormante_jours',
                           'delai_relance_avant_echeance_jours',
                           'delai_client_ancien_mois',
                           'validation_conversion_active',
                           'delai_compte_non_travaille_jours',
                           'seuil_validation_devis_niveau_1',
                           'seuil_validation_devis_niveau_2',
                           'lignes_libres_autorisees',
                           'delai_score_perime_jours',
                           'duree_comptabilisation_mois',
                           'seuil_ecart_hypothese_pct',
                           'seuil_ecart_alerte_pct'
                       ))");

        DB::statement("ALTER TABLE core_parametre_filiale ADD CONSTRAINT chk_parametre_filiale_valeur
                       CHECK (valeur <> '')");

        DB::statement("ALTER TABLE core_parametre_filiale ADD CONSTRAINT chk_parametre_filiale_type
                       CHECK (type IN ('entier','decimal','booleen','montant'))");

        DB::statement("ALTER TABLE core_parametre_filiale ADD CONSTRAINT chk_parametre_filiale_module
                       CHECK (module IN ('core','suivi','pilotage'))");

        DB::statement("ALTER TABLE core_parametre_filiale ADD CONSTRAINT chk_parametre_filiale_valeur_booleen
                       CHECK (type <> 'booleen' OR valeur IN ('0','1'))");

        // Deploiement 2026-12-11 : REGEXP_LIKE() est une fonction MySQL 8,
        // refusee par MariaDB dans une clause CHECK (erreur 1901). L'operateur
        // REGEXP est, lui, supporte nativement par les deux SGBD.
        DB::statement("ALTER TABLE core_parametre_filiale ADD CONSTRAINT chk_parametre_filiale_valeur_entier
                       CHECK (type NOT IN ('entier','montant') OR valeur REGEXP '^[0-9]+$')");

        DB::statement("ALTER TABLE core_parametre_filiale ADD CONSTRAINT chk_parametre_filiale_valeur_decimal
                       CHECK (type <> 'decimal' OR valeur REGEXP '^[0-9]+(\\\\.[0-9]{1,4})?$')");
    }

    public function down(): void
    {
        Schema::dropIfExists('core_parametre_filiale');
    }
};
