<?php

// ARCHI-L5 § modele_donnees « pilotage_etape_bareme » —
// docs/schema-donnees.md lignes 544-546. EF-P3.1, EF-P3.2. Etapes ordonnees
// d'une VERSION de barème, avec les deux colonnes de probabilite. Nature
// Commerciale.
//
// EF-P3.2 : proba_avec_concurrence et proba_sans_concurrence dans
// [0,01 ; 0,99] (lecture precise de « ]0,1[ », docs/schema-donnees.md ligne
// 546), sans_concurrence >= avec_concurrence. JAMAIS un flottant, ni en
// base, ni en PHP, ni en JSON (ADR-L5-01).
//
// La croissance PAR RANG (EF-P3.2) est une contrainte MULTI-LIGNES : elle
// n'est PAS en base, elle est verifiee par Pilotage\Services\ActivationBareme
// a l'activation (ADR-L5-03), mission separee. Le filet qui la rend durable
// est l'IMMUABILITE de la version activee, posee par la migration de
// triggers (2026_09_18_000412).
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
        Schema::create('pilotage_etape_bareme', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->foreignId('bareme_id')->constrained('pilotage_bareme_entree');

            $table->smallInteger('rang');
            $table->string('libelle', 120);
            $table->decimal('proba_avec_concurrence', 5, 4);
            $table->decimal('proba_sans_concurrence', 5, 4);

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('bareme_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement('ALTER TABLE pilotage_etape_bareme ADD CONSTRAINT chk_etape_bareme_libelle
                       CHECK (TRIM(libelle) <> \'\')');

        DB::statement('ALTER TABLE pilotage_etape_bareme ADD CONSTRAINT chk_etape_bareme_rang
                       CHECK (rang >= 1)');

        DB::statement('ALTER TABLE pilotage_etape_bareme ADD CONSTRAINT chk_etape_bareme_probas
                       CHECK (proba_avec_concurrence BETWEEN 0.0100 AND 0.9900
                              AND proba_sans_concurrence BETWEEN 0.0100 AND 0.9900
                              AND proba_sans_concurrence >= proba_avec_concurrence)');

        DB::statement('CREATE UNIQUE INDEX uq_etape_bareme_rang
                       ON pilotage_etape_bareme (bareme_id, rang)');

        // Deploiement 2026-12-11 (MariaDB n'a pas la syntaxe d'index fonctionnel de MySQL 8).
        $this->creerIndexUniqueFonctionnel('pilotage_etape_bareme', 'uq_etape_bareme_libelle', [
            'bareme_id',
            ['expr' => 'LOWER(TRIM(libelle))', 'nom' => 'libelle_min', 'type' => 'string:120'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('pilotage_etape_bareme');
    }
};
