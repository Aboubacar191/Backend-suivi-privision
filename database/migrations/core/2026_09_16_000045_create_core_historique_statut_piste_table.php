<?php

// ARCHI-L2 § modele_donnees « core.historique_statut_piste » —
// docs/schema-donnees.md lignes 230-231. Nature Commerciale.
//
// Table en AJOUT SEUL (append-only) : ni UPDATE ni DELETE. C'est la trace
// d'historisation exigee par RG-22 en contrepartie de l'absence de
// suppression physique sur core.piste. Ecrite dans LA MEME TRANSACTION que
// la mise a jour de piste.statut, par Core\Services\TransitionStatutPiste
// (mission separee).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.historique_statut_piste', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->foreignId('piste_id')->constrained('core.piste');

            $table->string('ancien_statut', 20);
            $table->string('nouveau_statut', 20);

            $table->foreignId('motif_id')->nullable()->constrained('core.motif_perte');
            $table->text('commentaire')->nullable();

            $table->timestampTz('date')->useCurrent();

            $table->foreignId('auteur_id')->constrained('core.utilisateur');

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('piste_id');
            $table->index('motif_id');
            $table->index('auteur_id');
            $table->index('created_by');
            $table->index('updated_by');
            $table->index('date');
        });

        // Fil des changements de statut d'une piste, du plus recent au plus
        // ancien.
        DB::statement('CREATE INDEX ix_historique_statut_piste_piste_date
                       ON core.historique_statut_piste (piste_id, date DESC)');
    }

    public function down(): void
    {
        Schema::dropIfExists('core.historique_statut_piste');
    }
};
