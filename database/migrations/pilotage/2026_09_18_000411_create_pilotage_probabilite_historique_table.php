<?php

// ARCHI-L5 § modele_donnees « pilotage_probabilite_historique » —
// docs/schema-donnees.md lignes 572-575. EF-P5.7 (« une ligne a chaque
// changement »), RG-P20. Table EN AJOUT SEUL, la plus volumineuse du
// module. Nature Commerciale.
//
// probabilite atteint 0 et 1 (contrairement aux etapes de barème) : RG-P09
// impose 0 a une piste perdue/abandonnee et 1 a une piste gagnee.
//
// declencheur est une LISTE BLANCHE, meme raison que source_preremplissage.
//
// uq_probabilite_historique_evenement EST LA CLE NATURELLE D'IDEMPOTENCE
// DES ECOUTEURS (ADR-L5-05, mission separee) : date porte la DATE METIER
// TRANSPORTEE PAR L'EVENEMENT, jamais now(). Un rejeu de file (tries = 5)
// reproduit la meme cle et n'ajoute aucune ligne.
//
// TABLE EN AJOUT SEUL : aucun UPDATE hors de l'upsert d'idempotence, aucun
// DELETE, aucun SoftDeletes. AUCUNE FK vers le schema suivi.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pilotage_probabilite_historique', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->foreignId('piste_id')->constrained('core_piste');

            $table->timestampTz('date');
            $table->decimal('probabilite', 5, 4);
            $table->smallInteger('score')->nullable();
            $table->bigInteger('valeur_piste');
            $table->bigInteger('ca_pondere');
            $table->string('declencheur', 40);

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('piste_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement('ALTER TABLE pilotage_probabilite_historique ADD CONSTRAINT chk_probabilite_historique_probabilite
                       CHECK (probabilite BETWEEN 0.0000 AND 1.0000)');

        DB::statement('ALTER TABLE pilotage_probabilite_historique ADD CONSTRAINT chk_probabilite_historique_montants
                       CHECK (valeur_piste >= 0 AND ca_pondere >= 0)');

        DB::statement('ALTER TABLE pilotage_probabilite_historique ADD CONSTRAINT chk_probabilite_historique_score
                       CHECK (score IS NULL OR score BETWEEN 0 AND 100)');

        DB::statement("ALTER TABLE pilotage_probabilite_historique ADD CONSTRAINT chk_probabilite_historique_declencheur
                       CHECK (declencheur IN ('entree_pipeline', 'evaluation', 'correction_base', 'devis_emis', 'devis_accepte', 'piste_perdue', 'piste_abandonnee'))");

        DB::statement('CREATE UNIQUE INDEX uq_probabilite_historique_evenement
                       ON pilotage_probabilite_historique (piste_id, declencheur, date)');

        // Courbe d'evolution d'une piste (EF-P4.9, EF-P5.7), couverte par le
        // prefixe de l'index unique ci-dessus mais nommee explicitement
        // pour un acces sans le troisieme filtre.
        DB::statement('CREATE INDEX ix_probabilite_historique_piste_date
                       ON pilotage_probabilite_historique (piste_id, date)');
    }

    public function down(): void
    {
        Schema::dropIfExists('pilotage_probabilite_historique');
    }
};
