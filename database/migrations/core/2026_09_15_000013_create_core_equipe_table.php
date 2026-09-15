<?php

// ARCHI-L1 § modele_donnees « core.equipe ». responsable_id est NULL : une
// equipe peut exister avant que son responsable soit nomme. La regle « le
// responsable appartient a la meme filiale que l'equipe » est portee par le
// service et la FormRequest (exists filtre sur filiale_id), pas par la base :
// utilisateur.filiale_id est nullable (comptes groupe), une FK composite ne
// saurait pas l'exprimer.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.equipe', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->string('libelle', 150);
            $table->foreignId('responsable_id')->nullable()->constrained('core.utilisateur');
            $table->boolean('actif')->default(true); // aucune suppression : actif = false

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('responsable_id');
            $table->index('actif');
        });

        // Deux equipes homonymes dans une filiale rendraient la derivation
        // d'equipe (ADR-L0-11) ambigue. Insensible a la casse : la saisie ne
        // l'est pas.
        DB::statement('CREATE UNIQUE INDEX uq_equipe_filiale_libelle
                       ON core.equipe (filiale_id, lower(libelle))');
    }

    public function down(): void
    {
        Schema::dropIfExists('core.equipe');
    }
};
