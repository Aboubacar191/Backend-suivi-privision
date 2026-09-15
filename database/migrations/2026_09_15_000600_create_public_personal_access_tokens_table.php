<?php

// ADR-L1-02 (contrat gele ARCHI-L1) : table d'infrastructure Sanctum, hors
// du dictionnaire metier. Vit dans public, JAMAIS dans core (US-11, CA-11).
// La migration du paquet (2019_12_14_000001) n'est que PUBLIABLE, pas
// chargee automatiquement (verifie : publishesMigrations, pas
// loadMigrationsFrom) : elle est donc reecrite ici, schema qualifie
// explicitement. tokenable est polymorphe : AUCUNE cle etrangere vers core.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public.personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('tokenable_type');
            $table->unsignedBigInteger('tokenable_id');
            $table->index(['tokenable_type', 'tokenable_id']);
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampTz('expires_at')->nullable()->index();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public.personal_access_tokens');
    }
};
