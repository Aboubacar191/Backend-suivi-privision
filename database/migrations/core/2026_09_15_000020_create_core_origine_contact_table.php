<?php

// ARCHI-L1 § modele_donnees « core_origine_contact ». Referentiel de filiale
// (EF-2.1). AUCUNE suppression physique (RG-18, CA-24) : aucune route DELETE
// n'est exposee, et l'evenement Eloquent deleting leve une exception cote
// modele (classe abstraite Modules\Core\Models\Referentiel).

use Database\Migrations\Concerns\IndexFonctionnelCompatibleMariaDb;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    use IndexFonctionnelCompatibleMariaDb;

    public function up(): void
    {
        Schema::create('core_origine_contact', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->string('libelle', 100);
            $table->smallInteger('ordre')->default(0);
            $table->boolean('actif')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('created_by');
            $table->index('updated_by');
            $table->index('actif');
            // L'ordre est l'ordre d'affichage impose, toute liste est triee dessus.
            $table->index(['filiale_id', 'ordre']);
        });

        // Un referentiel en double fausse les statistiques qui l'agregent
        // (EF-2.7 a venir). Insensible a la casse, la saisie ne l'etant pas.
        // Deploiement 2026-12-11 (MariaDB n'a pas la syntaxe d'index fonctionnel de MySQL 8).
        $this->creerIndexUniqueFonctionnel('core_origine_contact', 'uq_origine_contact_filiale_libelle', [
            'filiale_id',
            ['expr' => 'lower(libelle)', 'nom' => 'libelle_min', 'type' => 'string:100'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('core_origine_contact');
    }
};
