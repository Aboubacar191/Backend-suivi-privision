<?php

// ARCHI-L2 § modele_donnees « core_devis » — docs/schema-donnees.md
// lignes 319-329. Nature Commerciale. EN-TETE SEUL en L2 : les lignes
// (suivi_ligne_devis) sont L4 — cette table doit exister sans elles.
//
// L'enum COMPLET de statut est pose des L2 (ADR-L2-05) : 'en_validation',
// 'valide' et 'remplace' sont INATTEIGNABLES sans le module suivi, mais ne
// sont pas retires de l'enum, sans quoi l'installation d'un second produit
// exigerait une migration de type.
//
// LES TOTAUX SONT STOCKES SUR L'EN-TETE ET FONT AUTORITE (ADR-L2-05). Qui
// les ecrit depend du module installe : en L2 ils sont SAISIS (FormRequest,
// mission separee) ; en L4 ils sont RECALCULES par Suivi\Services\CalculDevis.
// core ne lit JAMAIS suivi_ligne_devis.
//
// AUCUNE numerotation en L2 (RG-32 et core_compteur_devis sont L4,
// AMB-L2-05) : numero reste NULL, sauf devis externe (externe = true).
//
// SUPPRESSION PHYSIQUE INTERDITE (RG-22) : un devis sort par statut.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_devis', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->foreignId('piste_id')->constrained('core_piste');

            $table->string('numero', 30)->nullable();
            $table->smallInteger('version')->default(1);

            $table->foreignId('parent_id')->nullable()->constrained('core_devis');
            $table->foreignId('contact_destinataire_id')->nullable()->constrained('core_contact');

            $table->date('date_emission')->nullable();
            $table->date('date_validite')->nullable();
            $table->date('date_acceptation')->nullable();

            $table->bigInteger('total_ht')->default(0); // FCFA entier
            $table->bigInteger('total_tva')->default(0);
            $table->bigInteger('total_ttc')->default(0);
            $table->bigInteger('total_recurrent_mensuel_ht')->default(0);
            $table->smallInteger('duree_engagement_mois')->nullable();

            $table->char('devise', 3)->default('XOF'); // ADR-L0-06 : mono-devise v1, colonne conservee
            $table->decimal('remise_globale', 5, 2)->default(0); // pourcentage, pas un montant

            $table->string('statut', 20)->default('brouillon');

            $table->string('pdf_path')->nullable();
            $table->string('mode_remise', 20)->nullable();
            $table->boolean('externe')->default(false);

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('piste_id');
            $table->index('parent_id');
            $table->index('contact_destinataire_id');
            $table->index('created_by');
            $table->index('updated_by');
            $table->index('statut');
            $table->index('numero');
            $table->index('date_emission');
        });

        DB::statement("ALTER TABLE core_devis ADD CONSTRAINT chk_devis_statut
                       CHECK (statut IN ('brouillon','en_validation','valide','emis','accepte','refuse','expire','remplace'))");

        DB::statement('ALTER TABLE core_devis ADD CONSTRAINT chk_devis_totaux_positifs
                       CHECK (total_ht >= 0 AND total_tva >= 0 AND total_ttc >= 0 AND total_recurrent_mensuel_ht >= 0)');

        DB::statement('ALTER TABLE core_devis ADD CONSTRAINT chk_devis_remise_globale
                       CHECK (remise_globale BETWEEN 0 AND 100)');

        DB::statement('ALTER TABLE core_devis ADD CONSTRAINT chk_devis_dates
                       CHECK (date_validite IS NULL OR date_emission IS NULL OR date_validite >= date_emission)');

        DB::statement("ALTER TABLE core_devis ADD CONSTRAINT chk_devis_mode_remise
                       CHECK (mode_remise IS NULL OR mode_remise IN ('email','main_propre'))");

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_devis_parent_pas_soi_meme BEFORE UPDATE ON core_devis
            FOR EACH ROW
            BEGIN
                IF NEW.parent_id IS NOT NULL AND NEW.parent_id = NEW.id THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'chk_devis_parent_pas_soi_meme: parent_id ne peut pas pointer sur soi-meme';
                END IF;
            END
        SQL);

        // « numero varchar(30) NULL UNIQUE par filiale » (schema ligne 320).
        // Partiel : en L2 la quasi-totalite des devis ont numero NULL.
        DB::statement('CREATE UNIQUE INDEX uq_devis_numero
                       ON core_devis (filiale_id, numero)');

        // La fiche piste liste les devis et leurs versions.
        DB::statement('CREATE INDEX ix_devis_piste_version ON core_devis (piste_id, version DESC)');

        // GET /devis filtre par statut.
        DB::statement('CREATE INDEX ix_devis_filiale_statut ON core_devis (filiale_id, statut)');
    }

    public function down(): void
    {
        Schema::dropIfExists('core_devis');
    }
};
