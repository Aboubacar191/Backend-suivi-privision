<?php

// ARCHI-L1 § modele_donnees « core_groupe ». Racine du groupe multi-filiales
// (Abidjan, zone UEMOA). Pas de filiale_id : le groupe est au-dessus de la
// filiale. Pas de created_by/updated_by : la premiere ligne precede tout
// utilisateur (tracabilite par core_journal_audit).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_groupe', function (Blueprint $table) {
            $table->id();

            $table->string('raison_sociale', 150);
            $table->char('devise_consolidation', 3)->default('XOF');
            $table->string('logo_path')->nullable();
            $table->boolean('actif')->default(true);

            // Horodatage avec fuseau (ARCHI-L0 standards.format_date : stockage
            // timestamptz en UTC). timestamps() produirait "timestamp without
            // time zone" : proscrit (QA-L0 BUG-06).
            $table->timestampsTz();

            $table->index('actif');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_groupe');
    }
};
