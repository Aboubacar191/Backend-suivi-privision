<?php

// ARCHI-L2 § modele_donnees « core_tiers » — RG-21, RG-25, EF-4.2, EF-4.3.
// Nature Commerciale (Modules\Core\Models\Tiers::natureCloisonnement()).
//
// TROIS COLONNES DE CYCLE : contact_facturation_id, piste_origine_id et
// devis_origine_id referencent des tables creees APRES core_tiers dans
// l'ordre impose (contact -> piste -> ... -> devis, ARCHI-L2
// conventions.ordre_de_realisation_impose). Le contrat ne cadre
// explicitement que piste_origine_id/devis_origine_id ("ces deux FK sont
// ajoutees par une migration ALTER TABLE DISTINCTE"), mais le meme
// raisonnement s'applique a contact_facturation_id : core_contact est cree
// APRES core_tiers. Les trois colonnes sont donc posees ici en simples
// unsignedBigInteger nullable, SANS contrainte de cle etrangere ; la
// contrainte est ajoutee par 2026_09_16_000050_ajouter_fk_differees_tiers_et_historique_statut_tiers.php
// une fois core_contact, core_piste et core_devis crees. Signale dans le
// rapport de livraison (pas une ambiguite MOA : une contrainte d'ordre de
// migration, pas une question de perimetre metier).
//
// Colonnes de facturation (adresse_facturation, contact_facturation_id,
// conditions_paiement) : objet valide MOA le 14/09/2026 (docs/decisions.md),
// consigne comme deverrouille par la mission — AUCUNE validation en attente.
//
// AUCUN CHECK n'exige rccm/compte_contribuable/adresse_facturation/
// contact_facturation_id/conditions_paiement au statut 'client' : deliberement
// (import initial de clients existants sans dossier de facturation, CDC
// § 4.3). L'exigence de RG-25/EF-4.2 est portee par
// Core\Services\ConversionTiers (mission separee), pas par cette migration.
//
// SUPPRESSION PHYSIQUE INTERDITE (RG-22) : aucun SoftDeletes, aucune route
// DELETE, archivage par statut = 'archive'.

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
        Schema::create('core_tiers', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core_filiale');

            $table->string('code_client', 20)->nullable();
            $table->string('raison_sociale', 150);
            $table->string('groupe_appartenance', 150)->nullable();
            $table->string('forme_juridique', 100)->nullable();
            $table->bigInteger('capital')->nullable(); // FCFA entier (CLAUDE.md regle 6)
            $table->string('activite', 255)->nullable(); // secteur d'activite
            $table->string('rccm', 50)->nullable();
            $table->string('compte_contribuable', 50)->nullable();
            $table->string('adresse_geo', 255)->nullable();
            $table->string('adresse_postale', 255)->nullable();
            $table->string('ville', 100)->nullable();
            $table->string('email', 180)->nullable();
            $table->string('site_web', 255)->nullable();
            $table->string('telephone', 40)->nullable();
            $table->string('fax', 40)->nullable();
            $table->integer('nb_filiales')->nullable();
            $table->integer('nb_agences')->nullable();
            $table->date('date_creation')->nullable();
            $table->integer('effectif')->nullable();
            $table->bigInteger('chiffre_affaires')->nullable(); // FCFA entier
            $table->text('actionnariat')->nullable();
            $table->string('statut', 20)->default('prospect');

            $table->foreignId('titulaire_id')->nullable()->constrained('core_utilisateur');

            $table->date('converti_at')->nullable(); // date metier sans heure (standards.format_date)

            // FK differees — voir migration 000050 (en-tete de fichier).
            $table->unsignedBigInteger('piste_origine_id')->nullable();
            $table->unsignedBigInteger('devis_origine_id')->nullable();

            $table->smallInteger('complete_pct')->default(0);

            // Colonnes de facturation — validees MOA, voir en-tete.
            $table->string('adresse_facturation', 255)->nullable();
            $table->unsignedBigInteger('contact_facturation_id')->nullable(); // FK differee, ON DELETE RESTRICT (000050)
            $table->string('conditions_paiement', 120)->nullable();

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('titulaire_id');
            $table->index('piste_origine_id');
            $table->index('devis_origine_id');
            $table->index('contact_facturation_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement("ALTER TABLE core_tiers ADD CONSTRAINT chk_tiers_statut
                       CHECK (statut IN ('prospect','client','ancien_client','archive'))");

        DB::statement('ALTER TABLE core_tiers ADD CONSTRAINT chk_tiers_complete_pct
                       CHECK (complete_pct BETWEEN 0 AND 100)');

        // RG-21 — index unique partiel : doublon de NOM EXACT interdit par
        // filiale, sauf pour les tiers archives (predicat ADR-L2-03,
        // AMB-L2-01). C'est aussi l'index que lit la detection de doublon.
        // Deploiement 2026-12-11 (MariaDB n'a pas la syntaxe d'index fonctionnel de MySQL 8).
        $this->creerIndexUniqueFonctionnel('core_tiers', 'uq_tiers_raison_sociale_active', [
            ['expr' => "CASE WHEN statut <> 'archive' THEN filiale_id END", 'nom' => 'filiale_id_active', 'type' => 'unsignedBigInteger'],
            ['expr' => "CASE WHEN statut <> 'archive' THEN lower(raison_sociale) END", 'nom' => 'raison_sociale_min_active', 'type' => 'string:150'],
        ]);

        // « code_client varchar(20) NULL UNIQUE par filiale » (schema ligne 179).
        DB::statement('CREATE UNIQUE INDEX uq_tiers_code_client
                       ON core_tiers (filiale_id, code_client)');

        // RG-21 — RCCM interroge a CHAQUE POST /tiers : sans index, balayage
        // complet d'une table a volume eleve. Non unique (alerte confirmable).
        DB::statement('CREATE INDEX ix_tiers_rccm ON core_tiers (rccm)');

        // GET /tiers ?statut est le filtre de liste le plus frequent.
        DB::statement('CREATE INDEX ix_tiers_filiale_statut ON core_tiers (filiale_id, statut)');
    }

    public function down(): void
    {
        Schema::dropIfExists('core_tiers');
    }
};
