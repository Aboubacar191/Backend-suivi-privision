<?php

// ADR-L1-02 (contrat gele ARCHI-L1) : table d'infrastructure
// spatie/laravel-permission, rattachement role <-> utilisateur. Vit dans
// public. Polymorphe (model_type/model_id) : AUCUNE cle etrangere vers
// core.utilisateur, donc aucune dependance inter-schema. model_type vaudra
// 'Modules\Core\Models\Utilisateur' (ADR-L1-01).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public.model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');

            $table->index(['model_id', 'model_type'], 'model_has_roles_model_id_model_type_index');

            $table->foreign('role_id')
                ->references('id')
                ->on('public.roles')
                ->onDelete('cascade');

            $table->primary(['role_id', 'model_id', 'model_type'], 'model_has_roles_role_model_type_primary');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public.model_has_roles');
    }
};
