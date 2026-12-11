<?php

// ARCHI-L6 § modele_donnees « pilotage_jeu_hypotheses » —
// docs/schema-donnees.md lignes 577-583. EF-P6.1, EF-P6.2, EF-P6.5, EF-P6.6,
// EF-P6.7, EF-P6.9, RG-P14, RG-P19, RG-P20. TABLE CENTRALE DU LOT : c'est
// elle qui porte RG-P14 et le gel d'EF-P6.6. Nature Commerciale
// (conventions.nature_de_cloisonnement_des_six_tables_de_L6).
//
// ARITHMETIQUE ENTIERE IMPOSEE (ADR-L6-01) : taux_closing, taux_piste_offre
// sont des decimal(5,4) MANIPULES EN DIX-MILLIEMES par les services (mission
// separee) ; rdv_moyens_par_offre est un decimal(4,1) — un NOMBRE MOYEN, pas
// un taux. Jamais de float ni de double.
//
// CONTRAINTE D'EXCLUSION ex_jeu_hypotheses_periode_active (ADR-L6-02,
// RG-P14) : EXACTEMENT UN jeu 'actif' par filiale et par periode, sans
// chevauchement. Exige l'extension btree_gist, creee par la migration
// precedente (2026_09_23_000415). BORNES FERMEES DES DEUX COTES ('[]') :
// une periode metier inclut son dernier jour.
//
// CE QU'IL NE FAUT PAS AJOUTER : AUCUN index unique partiel « un seul actif
// par filiale ». RG-P14 dit « par filiale ET PAR PERIODE » — deux jeux
// actifs sur des periodes disjointes sont LEGITIMES (preparation d'une
// periode a l'avance). La contrainte d'exclusion, elle, dit exactement ce
// que la regle dit.
//
// GEL PAR COLONNE (ADR-L6-05, EF-P6.6) : trigger trg_jeu_hypotheses_gel,
// pose par la migration 2026_09_23_000422, en fin de plage.
//
// AUCUNE SUPPRESSION PHYSIQUE (RG-P20) : un jeu se termine en statut
// 'archive'. AUCUNE FK vers le schema suivi.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pilotage_jeu_hypotheses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filiale_id')->constrained('core_filiale');

            $table->string('libelle', 120);
            $table->date('date_debut');
            $table->date('date_fin');
            $table->bigInteger('objectif_ca');

            $table->decimal('taux_closing', 5, 4);
            $table->decimal('taux_piste_offre', 5, 4);
            $table->decimal('rdv_moyens_par_offre', 4, 1);

            $table->string('scenario', 10)->default('median');
            $table->string('statut', 14)->default('brouillon');

            $table->foreignId('valide_par')->nullable()->constrained('core_utilisateur');
            $table->timestampTz('valide_at')->nullable();

            // Auto-reference (EF-P6.6) : ajoutee SANS ->constrained() ici,
            // la FK est posee ci-dessous une fois la table creee.
            $table->foreignId('revision_de_id')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('core_utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core_utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('valide_par');
            $table->index('revision_de_id');
            $table->index('created_by');
            $table->index('updated_by');
            $table->index('statut');
            $table->index('date_debut');

            // DERIVE — GET /pilotage/hypotheses?statut (file des jeux d'une
            // filiale par etat).
            $table->index(['filiale_id', 'statut']);

            // DERIVE — « le jeu actif couvrant aujourd'hui », lu par la
            // tache planifiee et par GET /pilotage/suivi-periode. L'index
            // de la contrainte d'exclusion est un index GiST : il ne sert
            // PAS cet acces.
            $table->index(['filiale_id', 'date_debut', 'date_fin']);
        });

        DB::statement('ALTER TABLE pilotage_jeu_hypotheses
                       ADD CONSTRAINT fk_jeu_hypotheses_revision_de_id
                       FOREIGN KEY (revision_de_id) REFERENCES pilotage_jeu_hypotheses (id)');

        DB::statement('ALTER TABLE pilotage_jeu_hypotheses ADD CONSTRAINT chk_jeu_hypotheses_libelle
                       CHECK (TRIM(libelle) <> \'\')');

        DB::statement('ALTER TABLE pilotage_jeu_hypotheses ADD CONSTRAINT chk_jeu_hypotheses_objectif_ca
                       CHECK (objectif_ca > 0)');

        DB::statement('ALTER TABLE pilotage_jeu_hypotheses ADD CONSTRAINT chk_jeu_hypotheses_dates
                       CHECK (date_fin >= date_debut)');

        // DERIVE — borne de duree maximale (AMB-L6-03, lecture d'architecte,
        // aucune exigence ne la fixe) : GET /pilotage/suivi-periode et
        // GET /pilotage/cascade ne sont PAS pagines, et repartition_mensuelle
        // porte une ligne par mois.
        DB::statement('ALTER TABLE pilotage_jeu_hypotheses ADD CONSTRAINT chk_jeu_hypotheses_duree_max
                       CHECK (date_fin < DATE_ADD(date_debut, INTERVAL 24 MONTH))');

        // Bornes STRICTES des deux cotes (EF-P6.2 : « taux strictement
        // compris entre 0 et 100 % »). Le zero est exclu : c'est un
        // DIVISEUR dans la cascade (RG-P18).
        DB::statement('ALTER TABLE pilotage_jeu_hypotheses ADD CONSTRAINT chk_jeu_hypotheses_taux
                       CHECK (taux_closing > 0 AND taux_closing < 1
                              AND taux_piste_offre > 0 AND taux_piste_offre < 1)');

        DB::statement('ALTER TABLE pilotage_jeu_hypotheses ADD CONSTRAINT chk_jeu_hypotheses_rdv_moyens
                       CHECK (rdv_moyens_par_offre > 0)');

        DB::statement("ALTER TABLE pilotage_jeu_hypotheses ADD CONSTRAINT chk_jeu_hypotheses_scenario
                       CHECK (scenario IN ('prudent', 'median', 'offensif'))");

        DB::statement("ALTER TABLE pilotage_jeu_hypotheses ADD CONSTRAINT chk_jeu_hypotheses_statut
                       CHECK (statut IN ('brouillon', 'en_validation', 'actif', 'archive'))");

        // RG-P14 : l'activation SUPPOSE la validation du directeur general.
        DB::statement('ALTER TABLE pilotage_jeu_hypotheses ADD CONSTRAINT chk_jeu_hypotheses_validation
                       CHECK ((valide_par IS NULL) = (valide_at IS NULL)
                              AND (statut NOT IN (\'actif\', \'archive\') OR valide_par IS NOT NULL))');

        // En MySQL un CHECK ne peut pas referencer la colonne AUTO_INCREMENT id (erreur 3818) ;
        // l'auto-reference (revision_de_id = id) est verifiee dans le trigger BEFORE UPDATE ci-dessous.
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_jeu_hypotheses_exclusion_ins BEFORE INSERT ON pilotage_jeu_hypotheses
            FOR EACH ROW
            BEGIN
                IF NEW.statut = 'actif' AND EXISTS (
                    SELECT 1 FROM pilotage_jeu_hypotheses
                    WHERE filiale_id = NEW.filiale_id
                      AND statut = 'actif'
                      AND date_debut <= NEW.date_fin
                      AND date_fin >= NEW.date_debut
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ex_jeu_hypotheses_periode_active: chevauchement de periodes actives interdit (RG-P14)';
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_jeu_hypotheses_exclusion_upd BEFORE UPDATE ON pilotage_jeu_hypotheses
            FOR EACH ROW
            BEGIN
                IF NEW.revision_de_id IS NOT NULL AND NEW.revision_de_id = NEW.id THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'chk_jeu_hypotheses_revision_de_id: revision_de_id ne peut pas pointer sur soi-meme';
                END IF;
                IF NEW.statut = 'actif' AND EXISTS (
                    SELECT 1 FROM pilotage_jeu_hypotheses
                    WHERE filiale_id = NEW.filiale_id
                      AND statut = 'actif'
                      AND id <> NEW.id
                      AND date_debut <= NEW.date_fin
                      AND date_fin >= NEW.date_debut
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ex_jeu_hypotheses_periode_active: chevauchement de periodes actives interdit (RG-P14)';
                END IF;
            END
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('pilotage_jeu_hypotheses');
    }
};
