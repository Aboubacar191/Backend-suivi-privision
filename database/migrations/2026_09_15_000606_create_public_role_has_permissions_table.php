<?php

// ADR-L1-02 (contrat gele ARCHI-L1) : table d'infrastructure
// spatie/laravel-permission. Vit dans public. Creee mais VOLONTAIREMENT VIDE
// en L1 (ADR-L1-06 consequences).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public.role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');

            $table->foreign('permission_id')
                ->references('id')
                ->on('public.permissions')
                ->onDelete('cascade');

            $table->foreign('role_id')
                ->references('id')
                ->on('public.roles')
                ->onDelete('cascade');

            $table->primary(['permission_id', 'role_id'], 'role_has_permissions_permission_id_role_id_primary');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public.role_has_permissions');
    }
};
