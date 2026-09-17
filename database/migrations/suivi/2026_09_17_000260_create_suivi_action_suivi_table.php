<?php

// ARCHI-L3 § modele_donnees « suivi.action_suivi » —
// docs/schema-donnees.md lignes 501-505. Actions a suivre, jamais purgees
// (RG-22). Nature Commerciale. DERNIERE migration du lot : seule table de L3
// referencant une autre table de suivi (suivi.affectation_compte).
//
// AMB-L3-03 (cf rapport de livraison) : aucun CHECK n'impose piste_id OU
// affectation_id renseigne — regle non tranchee par la MOA. Portee par la
// FormRequest et le service (au moins l'un des deux), pas par la base.
//
// AUCUN CHECK n'impose activite_realisation_id quand statut='realisee' :
// docs/api.md rend activite_id facultatif a la realisation.
//
// AUCUNE SUPPRESSION PHYSIQUE (RG-22) : une action abandonnee passe en statut
// 'annulee' avec motif. AUCUNE FK vers le schema pilotage.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suivi.action_suivi', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->foreignId('piste_id')->nullable()->constrained('core.piste');
            $table->foreignId('affectation_id')->nullable()->constrained('suivi.affectation_compte');
            $table->foreignId('activite_origine_id')->nullable()->constrained('core.activite');
            $table->foreignId('activite_realisation_id')->nullable()->constrained('core.activite');

            $table->string('libelle', 255);
            $table->foreignId('responsable_id')->constrained('core.utilisateur');
            $table->foreignId('assigne_par')->nullable()->constrained('core.utilisateur');

            $table->date('echeance'); // NOT NULL — seule colonne de date obligatoire
            $table->string('priorite', 10)->default('normale');
            $table->string('statut', 12)->default('a_faire');

            $table->smallInteger('nb_reports')->default(0);
            $table->string('motif', 255)->nullable();

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('piste_id');
            $table->index('affectation_id');
            $table->index('activite_origine_id');
            $table->index('activite_realisation_id');
            $table->index('responsable_id');
            $table->index('assigne_par');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement("ALTER TABLE suivi.action_suivi ADD CONSTRAINT chk_action_suivi_statut
                       CHECK (statut IN ('a_faire','en_cours','realisee','annulee'))");

        // DERIVE — meme vocabulaire de priorite que suivi.affectation_compte.
        DB::statement("ALTER TABLE suivi.action_suivi ADD CONSTRAINT chk_action_suivi_priorite
                       CHECK (priorite IN ('basse','normale','haute'))");

        DB::statement('ALTER TABLE suivi.action_suivi ADD CONSTRAINT chk_action_suivi_nb_reports
                       CHECK (nb_reports >= 0)');

        // Ecran le plus consulte du module : GET /suivi/actions
        // ?responsable_id&statut&en_retard. Index PARTIEL : les actions
        // realisees/annulees s'accumulent indefiniment sans jamais y figurer.
        DB::statement("CREATE INDEX idx_action_suivi_a_faire
                       ON suivi.action_suivi (filiale_id, responsable_id, echeance)
                       WHERE statut IN ('a_faire','en_cours')");
    }

    public function down(): void
    {
        Schema::dropIfExists('suivi.action_suivi');
    }
};
