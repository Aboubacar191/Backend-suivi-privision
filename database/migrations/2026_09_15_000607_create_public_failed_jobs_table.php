<?php

// ADR-L1-02 (contrat gele ARCHI-L1) : table d'infrastructure du framework.
// Vit dans public. ANTICIPEE : aucun job n'est mis en file en L1, mais
// QUEUE_FAILED_DRIVER vaut database-uuids par defaut — le jour ou un
// ecouteur de L2 echoue, l'absence de table produirait une SECONDE
// exception qui masquerait la premiere.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public.failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestampTz('failed_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public.failed_jobs');
    }
};
