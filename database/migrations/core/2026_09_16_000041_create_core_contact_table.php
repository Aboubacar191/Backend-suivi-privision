<?php

// ARCHI-L2 § modele_donnees « core.contact » — docs/schema-donnees.md
// lignes 216-217. Nature Commerciale.
//
// contact_facturation_id de core.tiers vise cette table : la FK est ajoutee
// par la migration 000050, posee apres celle-ci (cycle tiers <-> contact,
// voir l'en-tete de 000040).
//
// SUPPRESSION PHYSIQUE : non visee par RG-22 (qui porte sur piste, activite,
// devis) mais interdite par construction ici — actif = false est la
// desactivation. Aucune route DELETE /contacts/{id} (docs/api.md).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.contact', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->foreignId('tiers_id')->constrained('core.tiers');

            $table->string('nom', 100);
            $table->string('prenom', 100)->nullable();
            $table->string('fonction', 120)->nullable();
            $table->string('telephone', 40)->nullable();
            $table->string('email', 180)->nullable();

            $table->foreignId('fonction_decisionnelle_id')->nullable()->constrained('core.fonction_decisionnelle');

            $table->boolean('actif')->default(true);

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('tiers_id');
            $table->index('fonction_decisionnelle_id');
            $table->index('created_by');
            $table->index('updated_by');
            $table->index('actif');
        });

        // GET /tiers/{id}/contacts n'affiche que les contacts actifs par
        // defaut — acces le plus frequent, et destinataire de devis.
        DB::statement('CREATE INDEX ix_contact_tiers_actif ON core.contact (tiers_id) WHERE actif = true');
    }

    public function down(): void
    {
        Schema::dropIfExists('core.contact');
    }
};
