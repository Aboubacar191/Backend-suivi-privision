<?php

// ARCHI-L2 § modele_donnees « core_historique_statut_tiers » —
// docs/schema-donnees.md lignes 215-216. Nature Commerciale. ADR-L2-04
// (AMB-L2-03) : la DEMANDE de conversion prospect -> client est une ligne de
// cette table a valide_par NULL ; tiers.statut ne bascule qu'a la
// validation.
//
// devis_id reference core_devis, cree APRES cette migration dans l'ordre
// impose (conventions.ordre_de_realisation_impose place « historiques »
// avant « devis »). La colonne est donc posee ici en simple
// unsignedBigInteger nullable, sans contrainte ; la FK est ajoutee par
// 2026_09_16_000050_ajouter_fk_differees_tiers_et_historique_statut_tiers.php
// une fois core_devis cree. Meme raisonnement que pour core_tiers (voir
// l'en-tete de 000040) — signale dans le rapport de livraison.
//
// Table en AJOUT SEUL, SAUF valide_par : seule colonne modifiable apres
// insertion, au moment de la validation de la conversion (ADR-L2-04).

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
        Schema::create('core_historique_statut_tiers', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->foreignId('tiers_id')->constrained('core_tiers');

            $table->string('ancien_statut', 20);
            $table->string('nouveau_statut', 20);
            $table->text('motif')->nullable();

            $table->timestampTz('date')->useCurrent();

            // Renseignes quand la transition est causee par une piste gagnee
            // ou un devis accepte (SC-01) : alimentent tiers.piste_origine_id
            // / devis_origine_id.
            $table->foreignId('piste_id')->nullable()->constrained('core_piste');
            $table->unsignedBigInteger('devis_id')->nullable(); // FK differee, voir 000050

            $table->foreignId('valide_par')->nullable()->constrained('core_utilisateur'); // ADR-L2-04

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('tiers_id');
            $table->index('piste_id');
            $table->index('devis_id');
            $table->index('valide_par');
            $table->index('created_by');
            $table->index('updated_by');
            $table->index('date');
        });

        // Au plus UNE demande de conversion en attente par tiers (ADR-L2-04).
        // Sans cet index, deux POST /tiers/{id}/convertir concurrents
        // creeraient deux demandes et la seconde validation serait un no-op
        // silencieux.
        // Deploiement 2026-12-11 (MariaDB n'a pas la syntaxe d'index fonctionnel de MySQL 8).
        $this->creerIndexUniqueFonctionnel('core_historique_statut_tiers', 'uq_conversion_en_attente', [
            ['expr' => "CASE WHEN nouveau_statut = 'client' AND valide_par IS NULL THEN tiers_id END", 'nom' => 'tiers_id_conversion_en_attente', 'type' => 'unsignedBigInteger'],
        ]);

        // La fiche tiers affiche l'historique du plus recent au plus ancien.
        DB::statement('CREATE INDEX ix_historique_statut_tiers_tiers_date
                       ON core_historique_statut_tiers (tiers_id, date DESC)');
    }

    public function down(): void
    {
        Schema::dropIfExists('core_historique_statut_tiers');
    }
};
