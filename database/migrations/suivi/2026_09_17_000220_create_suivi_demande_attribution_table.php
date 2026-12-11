<?php

// ARCHI-L3 § modele_donnees « suivi_demande_attribution » —
// docs/schema-donnees.md lignes 446-489. Objet [A MIGRER — validation MOA
// requise], VALIDE MOA le 14/09/2026 (docs/decisions.md, le marqueur
// documente un etat d'avancement, pas une validation en attente). Sert
// EF-5.7 (Should) et RG-29 (Must). Nature Commerciale.
//
// Aucun statut 'annulee' ni 'caduque' : une demande sans objet est REFUSEE
// AVEC MOTIF, jamais effacee (RG-22).
//
// L'APPROBATION NE CREE RIEN PAR ELLE-MEME : elle autorise. La creation de
// l'affectation de compte ou de la piste reste un acte explicite, tracee
// separement (mission separee, Suivi\Services\DemandeAttribution).
//
// AUCUNE FK vers le schema pilotage.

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
        Schema::create('suivi_demande_attribution', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->foreignId('tiers_id')->constrained('core_tiers');
            $table->foreignId('demandeur_id')->constrained('core_utilisateur');

            $table->string('type', 20)->default('attribution_compte');
            $table->string('role_demande', 15)->nullable(); // RG-29
            $table->text('justification');

            $table->string('statut', 12)->default('en_attente');
            $table->foreignId('decideur_id')->nullable()->constrained('core_utilisateur');
            $table->string('motif_decision', 255)->nullable();
            $table->timestampTz('decide_at')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('tiers_id');
            $table->index('demandeur_id');
            $table->index('decideur_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement("ALTER TABLE suivi_demande_attribution ADD CONSTRAINT chk_demande_attribution_type
                       CHECK (type IN ('attribution_compte','ouverture_piste'))");

        DB::statement("ALTER TABLE suivi_demande_attribution ADD CONSTRAINT chk_demande_attribution_role_demande
                       CHECK (role_demande IN ('porteur','co_commercial'))");

        // RG-29 exige de dire a quel titre pour une ouverture de piste.
        DB::statement("ALTER TABLE suivi_demande_attribution ADD CONSTRAINT chk_demande_attribution_role_selon_type
                       CHECK ((type <> 'ouverture_piste' OR role_demande IS NOT NULL)
                          AND (type <> 'attribution_compte' OR role_demande IS NULL))");

        DB::statement("ALTER TABLE suivi_demande_attribution ADD CONSTRAINT chk_demande_attribution_statut
                       CHECK (statut IN ('en_attente','approuvee','refusee'))");

        // Une decision a toujours un decideur et une date.
        DB::statement("ALTER TABLE suivi_demande_attribution ADD CONSTRAINT chk_demande_attribution_decision
                       CHECK ((statut = 'en_attente') = (decideur_id IS NULL AND decide_at IS NULL))");

        // Une seule demande ouverte a la fois pour un meme couple.
        // Deploiement 2026-12-11 (MariaDB n'a pas la syntaxe d'index fonctionnel de MySQL 8).
        $this->creerIndexUniqueFonctionnel('suivi_demande_attribution', 'uq_demande_attribution_en_attente', [
            ['expr' => "CASE WHEN statut = 'en_attente' THEN tiers_id END", 'nom' => 'tiers_id_en_attente', 'type' => 'unsignedBigInteger'],
            ['expr' => "CASE WHEN statut = 'en_attente' THEN demandeur_id END", 'nom' => 'demandeur_id_en_attente', 'type' => 'unsignedBigInteger'],
            ['expr' => "CASE WHEN statut = 'en_attente' THEN type END", 'nom' => 'type_en_attente', 'type' => 'string:20'],
        ]);

        // File d'attente du responsable commercial.
        DB::statement('CREATE INDEX ix_demande_attribution_filiale_statut
                       ON suivi_demande_attribution (filiale_id, statut)');
    }

    public function down(): void
    {
        Schema::dropIfExists('suivi_demande_attribution');
    }
};
