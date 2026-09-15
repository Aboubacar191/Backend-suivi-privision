<?php

// ADR-L1-02 (contrat gele ARCHI-L1) : table d'infrastructure
// spatie/laravel-permission. Vit dans public. RGL1-01 : cinq roles semes par
// seeder (admin_groupe, dirigeant_groupe, dg_filiale, responsable_commercial,
// commercial), jamais en dur. teams => false (ADR-L1-06) : pas de colonne
// d'equipe multi-tenant ici — sans rapport avec core.equipe.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public.roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestampsTz();

            $table->unique(['name', 'guard_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public.roles');
    }
};
