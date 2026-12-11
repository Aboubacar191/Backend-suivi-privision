<?php

// ARCHI-L1 § modele_donnees « core_fonction_decisionnelle ». Referentiel de
// filiale (EF-2.2). Memes contraintes que core_origine_contact. Consommee en
// L2 par core_contact et le spectre de decision (L3) : RG-18 y prendra tout
// son sens. AUCUNE suppression physique (RG-18, CA-24).

use Database\Migrations\Concerns\IndexFonctionnelCompatibleMariaDb;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    use IndexFonctionnelCompatibleMariaDb;

    public function up(): void
    {
        Schema::create('core_fonction_decisionnelle', function (Blueprint $table) {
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
            $table->index(['filiale_id', 'ordre']);
        });

        // Deploiement 2026-12-11 (MariaDB n'a pas la syntaxe d'index fonctionnel de MySQL 8).
        $this->creerIndexUniqueFonctionnel('core_fonction_decisionnelle', 'uq_fonction_decisionnelle_filiale_libelle', [
            'filiale_id',
            ['expr' => 'lower(libelle)', 'nom' => 'libelle_min', 'type' => 'string:100'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('core_fonction_decisionnelle');
    }
};
