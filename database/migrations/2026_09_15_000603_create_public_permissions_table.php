<?php

// ADR-L1-02 (contrat gele ARCHI-L1) : table d'infrastructure
// spatie/laravel-permission. Vit dans public. Creee mais VOLONTAIREMENT VIDE
// en L1 : aucune permission granulaire n'est attribuee (ADR-L1-06
// consequences), la matrice du CDC etant tenue par role seul. Necessaire
// quand meme : PermissionRegistrar interroge les cinq tables du paquet au
// demarrage, en omettre une le casserait pour une economie de trois tables
// vides.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public.permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestampsTz();

            $table->unique(['name', 'guard_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public.permissions');
    }
};
