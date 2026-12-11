<?php

// ARCHI-L5 § modele_donnees « pilotage_grille_scoring » —
// docs/schema-donnees.md lignes 548-550. EF-P4.1, EF-P4.2, EF-P4.3, RG-P06.
// En-tete de VERSION, meme patron que pilotage_bareme_entree (ADR-L5-03).
// Nature Commerciale.
//
// score_min est une VALEUR CALCULEE (somme des options minimales,
// EF-P4.2), ECRITE PAR Pilotage\Services\ActivationGrille A L'ACTIVATION
// (ADR-L5-04, mission separee), jamais saisie. RG-P06 (somme des maxima =
// 100) est une contrainte d'AGREGAT sur trois tables : elle ne peut pas
// etre un CHECK, elle vit dans ce service. Le CHECK ci-dessous ne tient que
// le cas degenere score_min = 100 sur une grille ACTIVEE, qui annulerait le
// denominateur de RG-P08.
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
        Schema::create('pilotage_grille_scoring', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->foreignId('auteur_id')->constrained('core_utilisateur');

            $table->smallInteger('version');
            $table->date('date_effet')->nullable();
            $table->smallInteger('score_min')->default(0);
            $table->string('statut', 10)->default('brouillon');

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('auteur_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement('ALTER TABLE pilotage_grille_scoring ADD CONSTRAINT chk_grille_scoring_version
                       CHECK (version >= 1)');

        DB::statement("ALTER TABLE pilotage_grille_scoring ADD CONSTRAINT chk_grille_scoring_statut
                       CHECK (statut IN ('brouillon', 'actif', 'archive'))");

        DB::statement("ALTER TABLE pilotage_grille_scoring ADD CONSTRAINT chk_grille_scoring_date_effet
                       CHECK (statut = 'brouillon' OR date_effet IS NOT NULL)");

        // La grille degeneree score_min = 100 est interdite en base sur une
        // grille ACTIVEE (division par zero dans CalculProbabilite, ADR-L5-04).
        DB::statement("ALTER TABLE pilotage_grille_scoring ADD CONSTRAINT chk_grille_scoring_score_min
                       CHECK (statut <> 'actif' OR score_min BETWEEN 0 AND 99)");

        DB::statement('CREATE UNIQUE INDEX uq_grille_scoring_version
                       ON pilotage_grille_scoring (filiale_id, version)');

        // Deploiement 2026-12-11 (MariaDB n'a pas la syntaxe d'index fonctionnel de MySQL 8).
        $this->creerIndexUniqueFonctionnel('pilotage_grille_scoring', 'uq_grille_scoring_actif', [
            ['expr' => "CASE WHEN statut = 'actif' THEN filiale_id END", 'nom' => 'filiale_id_actif', 'type' => 'unsignedBigInteger'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('pilotage_grille_scoring');
    }
};
