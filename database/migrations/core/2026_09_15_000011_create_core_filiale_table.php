<?php

// ARCHI-L1 § modele_donnees « core_filiale ». Pas de filiale_id (elle EST la
// filiale), pas de created_by/updated_by. code immuable des qu'un devis est
// numerote (RG-32, porte par le service en L4, pas par cette migration).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_filiale', function (Blueprint $table) {
            $table->id();

            $table->foreignId('groupe_id')->constrained('core_groupe');

            $table->string('code', 10)->unique();
            $table->string('raison_sociale', 150);
            $table->char('pays', 2);
            $table->char('devise', 3)->default('XOF');
            $table->string('rccm', 50)->nullable();
            $table->string('compte_contribuable', 50)->nullable();
            $table->string('adresse')->nullable();
            $table->string('telephone', 30)->nullable();
            $table->string('email', 180)->nullable();
            $table->string('logo_path')->nullable();
            $table->boolean('actif')->default(true);

            $table->timestampsTz();

            $table->index('groupe_id');
            $table->index('actif');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_filiale');
    }
};
