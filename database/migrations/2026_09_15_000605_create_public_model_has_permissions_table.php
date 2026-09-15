<?php

// ADR-L1-02 (contrat gele ARCHI-L1) : table d'infrastructure
// spatie/laravel-permission. Vit dans public. Creee mais VOLONTAIREMENT VIDE
// en L1 (ADR-L1-06 consequences). Polymorphe : aucune FK vers
// core.utilisateur.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public.model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');

            $table->index(['model_id', 'model_type'], 'model_has_permissions_model_id_model_type_index');

            $table->foreign('permission_id')
                ->references('id')
                ->on('public.permissions')
                ->onDelete('cascade');

            $table->primary(['permission_id', 'model_id', 'model_type'], 'model_has_permissions_permission_model_type_primary');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public.model_has_permissions');
    }
};
