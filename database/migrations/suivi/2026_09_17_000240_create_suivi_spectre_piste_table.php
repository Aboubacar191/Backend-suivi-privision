<?php

// ARCHI-L3 § modele_donnees « suivi_spectre_piste » —
// docs/schema-donnees.md lignes 494-496. Spectre DE LA PISTE, copie du tiers
// a la creation, ajustable sans impact sur le tiers (RG-08). Nature
// Commerciale. Table LUE a chaque calcul de couverture (RG-09).
//
// AUCUNE FK vers suivi_spectre_decision (RG-08) : la ligne copiee ne sait pas
// de quelle ligne source elle vient. AUCUNE FK vers le schema pilotage.

use Database\Migrations\Concerns\IndexFonctionnelCompatibleMariaDb;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    use IndexFonctionnelCompatibleMariaDb;

    public function up(): void
    {
        Schema::create('suivi_spectre_piste', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->foreignId('piste_id')->constrained('core_piste');
            $table->foreignId('fonction_decisionnelle_id')->constrained('core_fonction_decisionnelle');
            $table->foreignId('contact_id')->nullable()->constrained('core_contact');

            $table->smallInteger('poids'); // RG-07 : 0..4

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('piste_id');
            $table->index('fonction_decisionnelle_id');
            $table->index('contact_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement('ALTER TABLE suivi_spectre_piste ADD CONSTRAINT chk_spectre_piste_poids
                       CHECK (poids BETWEEN 0 AND 4)');

        // Rend la copie RG-08 idempotente : un rejeu ne double aucun poids.
        DB::statement('CREATE UNIQUE INDEX uq_spectre_piste_contact
                       ON suivi_spectre_piste (piste_id, contact_id)');

        // Deploiement 2026-12-11 (MariaDB n'a pas la syntaxe d'index fonctionnel de MySQL 8).
        $this->creerIndexUniqueFonctionnel('suivi_spectre_piste', 'uq_spectre_piste_fonction_anonyme', [
            ['expr' => 'CASE WHEN contact_id IS NULL THEN piste_id END', 'nom' => 'piste_id_anonyme', 'type' => 'unsignedBigInteger'],
            ['expr' => 'CASE WHEN contact_id IS NULL THEN fonction_decisionnelle_id END', 'nom' => 'fonction_decisionnelle_id_anonyme', 'type' => 'unsignedBigInteger'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('suivi_spectre_piste');
    }
};
