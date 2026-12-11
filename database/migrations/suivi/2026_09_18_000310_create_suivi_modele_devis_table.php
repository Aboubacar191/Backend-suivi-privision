<?php

// ARCHI-L4 § modele_donnees « suivi_modele_devis » —
// docs/schema-donnees.md ligne 527-528. Entete, pied, mentions legales et
// logo du document PDF d'une filiale.
//
// Nature Structure (ADR-L4-08) : ni prix, ni client, ni montant — du
// parametrage d'edition. Un compte admin_groupe peut l'administrer, comme
// il administre les referentiels et les modules (docs/securite-droits.md
// ligne 118).
//
// UN SEUL MODELE PAR FILIALE (DERIVE) : le dictionnaire ne porte ni
// 'libelle', ni 'actif', ni 'defaut' — sans unicite, rien ne dirait lequel
// de deux modeles s'applique.
//
// logo_path : MEME REGIME QUE pdf_path ET bon_accord_path (ET-09) — fichier
// sur le disque prive 'local', jamais servi statiquement, jamais expose en
// clair dans une Resource.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suivi_modele_devis', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->unique()->constrained('core_filiale');

            $table->text('entete')->nullable();
            $table->text('pied')->nullable();
            $table->text('mentions_legales')->nullable();
            $table->string('logo_path')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('created_by');
            $table->index('updated_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suivi_modele_devis');
    }
};
