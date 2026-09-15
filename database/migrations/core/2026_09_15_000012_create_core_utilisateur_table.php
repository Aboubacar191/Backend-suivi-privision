<?php

// ARCHI-L1 § modele_donnees « core.utilisateur » et ADR-L1-01 : SEUL modele
// authentifiable de l'application. equipe_id n'est PAS cree ici : core.equipe
// ne peut pas encore exister (son responsable_id pointe sur cet utilisateur).
// La colonne equipe_id est ajoutee par un ALTER dedie (000014), qui casse le
// cycle utilisateur <-> equipe sans FK differee.
//
// AUCUNE colonne remember_token, email_verified_at ni name : non documentees
// (docs/schema-donnees.md). Le modele surcharge getRememberTokenName() pour
// neutraliser le mecanisme de Laravel sans colonne. AUCUNE colonne de
// compteur d'echecs ni de verrouillage : portee par le RateLimiter Redis
// (ADR-L1-07). Pas de created_by/updated_by : le premier administrateur n'a
// pas de createur (tracabilite par core.journal_audit).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.utilisateur', function (Blueprint $table) {
            $table->id();

            // NULL = compte groupe (admin_groupe, dirigeant_groupe) — ADR-L1-04.
            $table->foreignId('filiale_id')->nullable()->constrained('core.filiale');

            $table->string('nom', 100);
            $table->string('prenom', 100);
            $table->string('email', 180)->unique();
            $table->string('telephone', 30)->nullable();
            $table->string('fonction', 100)->nullable();
            $table->string('password'); // hachage argon2id, jamais expose (CA-13)
            $table->boolean('deux_facteurs')->default(false); // EF-1.6 reporte, reserve R-02
            $table->decimal('taux_remise_max', 5, 2)->nullable();
            $table->boolean('actif')->default(true); // sa mise a false purge les jetons (ADR-L1-08)
            $table->timestampTz('derniere_connexion_at')->nullable();

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('actif');
        });

        DB::statement('ALTER TABLE core.utilisateur ADD CONSTRAINT chk_utilisateur_taux_remise_max
                       CHECK (taux_remise_max IS NULL OR taux_remise_max BETWEEN 0 AND 100)');
    }

    public function down(): void
    {
        Schema::dropIfExists('core.utilisateur');
    }
};
