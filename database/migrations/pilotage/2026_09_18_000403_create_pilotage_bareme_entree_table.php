<?php

// ARCHI-L5 § modele_donnees « pilotage_bareme_entree » —
// docs/schema-donnees.md lignes 541-542. EF-P3.1, EF-P3.3, RG-P04. En-tete
// de VERSION : un barème = une version, jamais une entite mise a jour
// (ADR-L5-03). Nature Commerciale.
//
// L'immuabilite de la version activee (trigger BEFORE UPDATE/DELETE) est
// posee par une migration separee, en fin de plage
// (2026_09_18_000412_create_pilotage_trigger_immuabilite_bareme.php),
// APRES pilotage_etape_bareme, qu'elle reference aussi.
//
// AUCUNE FK vers le schema suivi.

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
        Schema::create('pilotage_bareme_entree', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->foreignId('auteur_id')->constrained('core_utilisateur');

            $table->smallInteger('version');
            $table->date('date_effet')->nullable();
            $table->string('statut', 10)->default('brouillon');

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('auteur_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement('ALTER TABLE pilotage_bareme_entree ADD CONSTRAINT chk_bareme_entree_version
                       CHECK (version >= 1)');

        DB::statement("ALTER TABLE pilotage_bareme_entree ADD CONSTRAINT chk_bareme_entree_statut
                       CHECK (statut IN ('brouillon', 'actif', 'archive'))");

        // Une version active sans date d'effet rend RG-P04 inauditable.
        DB::statement("ALTER TABLE pilotage_bareme_entree ADD CONSTRAINT chk_bareme_entree_date_effet
                       CHECK (statut = 'brouillon' OR date_effet IS NOT NULL)");

        DB::statement('CREATE UNIQUE INDEX uq_bareme_entree_version
                       ON pilotage_bareme_entree (filiale_id, version)');

        // Contrainte centrale du versionnement (ADR-L5-03) : « la version en
        // vigueur » de RG-P04 n'a de sens que s'il y en a exactement une.
        // Deploiement 2026-12-11 (MariaDB n'a pas la syntaxe d'index fonctionnel de MySQL 8).
        $this->creerIndexUniqueFonctionnel('pilotage_bareme_entree', 'uq_bareme_entree_actif', [
            ['expr' => "CASE WHEN statut = 'actif' THEN filiale_id END", 'nom' => 'filiale_id_actif', 'type' => 'unsignedBigInteger'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('pilotage_bareme_entree');
    }
};
