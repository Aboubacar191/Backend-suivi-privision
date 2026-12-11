<?php

// ARCHI-L1 § modele_donnees « core_equipe ». Creee AVANT core_utilisateur
// (conventions.ordre_des_migrations_L1) : le cycle equipe <-> utilisateur
// (equipe.responsable_id <-> utilisateur.equipe_id) se casse en creant
// d'abord l'equipe SANS responsable_id. La colonne est ajoutee par un ALTER
// dedie (000014), une fois core_utilisateur cree. created_by/updated_by sont
// ajoutes par un second ALTER (000015) pour la meme raison : ils
// referencent core_utilisateur, qui n'existe pas encore ici.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_equipe', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->string('libelle', 150);
            $table->boolean('actif')->default(true); // aucune suppression : actif = false

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('actif');
        });

        // Deux equipes homonymes dans une filiale rendraient la derivation
        // d'equipe (ADR-L0-11) ambigue. Insensible a la casse : la saisie ne
        // l'est pas.
        DB::statement('CREATE UNIQUE INDEX uq_equipe_filiale_libelle
                       ON core_equipe (filiale_id, (lower(libelle)))'); // MySQL 8 : index fonctionnel (double parentheses)
    }

    public function down(): void
    {
        Schema::dropIfExists('core_equipe');
    }
};
