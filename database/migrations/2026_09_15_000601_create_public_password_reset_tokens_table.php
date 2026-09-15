<?php

// ADR-L1-02 (contrat gele ARCHI-L1) : table d'infrastructure du framework,
// requise par EF-1.5 (Must) et par POST /auth/mot-de-passe/oubli et
// /reinitialisation (docs/api.md, API-L1.json). Vit dans public. Cle
// primaire l'e-mail, PAS de cle etrangere vers core.utilisateur.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public.password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestampTz('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public.password_reset_tokens');
    }
};
