<?php

// ARCHI-L2 § modele_donnees « core.piste » — docs/schema-donnees.md
// lignes 219-227. Nature Commerciale.
//
// AUCUNE colonne equipe_id (ADR-L0-11, docs/securite-droits.md lignes 54-65
// et 110-112) : l'equipe d'une piste se DERIVE des intervenants actifs de
// core.affectation_piste (mission separee), jamais d'une colonne comparee a
// null.
//
// motif_id IS NOT NULL si statut IN ('perdue','abandonnee') : porte par
// Core\Services\TransitionStatutPiste (mission separee), PAS par un CHECK —
// la base ne peut pas connaitre l'instant de la transition.
//
// porteur_id est une valeur COURANTE DENORMALISEE, la source de verite etant
// core.affectation_piste (invariant a tester en service, mission separee).
//
// SUPPRESSION PHYSIQUE INTERDITE (RG-22) : archive = true, aucun SoftDeletes,
// aucune route DELETE.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.piste', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->foreignId('tiers_id')->constrained('core.tiers');

            $table->string('intitule', 255);
            $table->text('besoin')->nullable();
            $table->bigInteger('budget_alloue')->nullable(); // FCFA entier
            $table->text('contraintes')->nullable();
            $table->date('date_decision_estimee')->nullable();

            $table->foreignId('origine_contact_id')->nullable()->constrained('core.origine_contact');

            $table->string('premier_contact_nom', 150)->nullable();
            $table->string('premier_contact_fonction', 120)->nullable();
            $table->smallInteger('premier_contact_pouvoir')->nullable();
            $table->date('date_premier_contact')->nullable();

            $table->string('statut', 20)->default('qualification');

            $table->foreignId('motif_id')->nullable()->constrained('core.motif_perte');

            $table->string('concurrence', 10)->default('inconnu'); // RG-P05 : lue par suivi ET pilotage

            $table->foreignId('porteur_id')->constrained('core.utilisateur');

            $table->boolean('archive')->default(false);

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('tiers_id');
            $table->index('origine_contact_id');
            $table->index('motif_id');
            $table->index('porteur_id');
            $table->index('created_by');
            $table->index('updated_by');
            $table->index('statut');
            $table->index('date_decision_estimee');
        });

        DB::statement("ALTER TABLE core.piste ADD CONSTRAINT chk_piste_statut
                       CHECK (statut IN ('qualification','en_cours','offre_emise','negociation','gagnee','perdue','abandonnee','veille'))");

        DB::statement("ALTER TABLE core.piste ADD CONSTRAINT chk_piste_concurrence
                       CHECK (concurrence IN ('oui','non','inconnu'))");

        DB::statement('ALTER TABLE core.piste ADD CONSTRAINT chk_piste_budget_alloue
                       CHECK (budget_alloue IS NULL OR budget_alloue >= 0)');

        DB::statement('ALTER TABLE core.piste ADD CONSTRAINT chk_piste_premier_contact_pouvoir
                       CHECK (premier_contact_pouvoir IS NULL OR premier_contact_pouvoir BETWEEN 1 AND 5)');

        // GET /pistes ?statut est l'ecran de liste principal, qui exclut par
        // defaut les pistes archivees (ET-03).
        DB::statement('CREATE INDEX ix_piste_filiale_statut_actif ON core.piste (filiale_id, statut) WHERE archive = false');

        // « mes pistes ».
        DB::statement('CREATE INDEX ix_piste_porteur_actif ON core.piste (porteur_id) WHERE archive = false');
    }

    public function down(): void
    {
        Schema::dropIfExists('core.piste');
    }
};
