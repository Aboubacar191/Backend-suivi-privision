<?php

// Migration de référence — montre les conventions attendues pour tout le projet.
// Réf. CDC CRM Groupe : § 7 (modèle de données), EF-5.1, RG-01, RG-02, RG-22.
//
// NOTE — QA-L0 (BUG-01) : ce fichier est un GABARIT, hors du chemin exécutable
// de php artisan migrate. Il revient au lot L2 (docs/lots.md). Voir le README
// de ce dossier pour le détail. Ne pas le redéplacer dans database/migrations
// sans créer au préalable les tables parentes qu'il référence
// (core.filiale, core.tiers, core.origine_contact, core.motif_perte,
// core.utilisateur).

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

            // Cloisonnement : présent sur toute table métier (RG-01).
            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->foreignId('tiers_id')->constrained('core.tiers');

            $table->string('intitule', 200);
            $table->text('besoin')->nullable();
            $table->bigInteger('budget_alloue')->nullable();   // FCFA entiers
            $table->text('contraintes')->nullable();
            $table->date('date_decision_estimee')->nullable();

            $table->foreignId('origine_contact_id')->constrained('core.origine_contact');
            $table->string('premier_contact_nom', 120)->nullable();
            $table->string('premier_contact_fonction', 120)->nullable();
            $table->unsignedTinyInteger('premier_contact_pouvoir')->nullable(); // 0..4
            $table->date('date_premier_contact');

            // Statuts communs au groupe, non paramétrables (RG-19).
            $table->enum('statut', [
                'qualification', 'en_cours', 'offre_emise', 'negociation',
                'gagnee', 'perdue', 'abandonnee', 'veille',
            ])->default('qualification');
            $table->foreignId('motif_id')->nullable()->constrained('core.motif_perte');

            // Lu par suivi ET pilotage : vit donc dans core (RG-P05).
            $table->enum('concurrence', ['oui', 'non', 'inconnu'])->default('inconnu');

            $table->foreignId('porteur_id')->constrained('core.utilisateur'); // RG-02
            $table->boolean('archive')->default(false);                       // RG-22

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            // Horodatage avec fuseau (ARCHI-L0 standards.format_date : stockage
            // timestamptz en UTC — groupe multi-pays, zone UEMOA). timestamps()
            // produirait "timestamp without time zone" : proscrit (QA-L0 BUG-06).
            $table->timestampsTz();

            $table->index(['filiale_id', 'statut']);
            $table->index(['porteur_id', 'statut']);
            $table->index('tiers_id');
        });

        DB::statement('ALTER TABLE core.piste ADD CONSTRAINT chk_piste_pouvoir
                       CHECK (premier_contact_pouvoir IS NULL
                              OR premier_contact_pouvoir BETWEEN 0 AND 4)');
    }

    public function down(): void
    {
        Schema::dropIfExists('core.piste');
    }
};
