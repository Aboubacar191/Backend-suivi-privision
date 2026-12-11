<?php

// ARCHI-L1 § modele_donnees « core_utilisateur » et ADR-L1-01 : SEUL modele
// authentifiable de l'application. core_equipe existe deja (000012) : cette
// migration inclut donc equipe_id des la creation. created_by/updated_by
// (auto-reference sur cette meme table) sont ajoutes par un ALTER dedie
// (000015), regroupe avec celui de core_equipe qui a la meme dependance
// (conventions.ordre_des_migrations_L1).
//
// AUCUNE colonne remember_token, email_verified_at ni name : non documentees
// (docs/schema-donnees.md). Le modele surcharge $rememberTokenName pour
// neutraliser le mecanisme de Laravel sans colonne. AUCUNE colonne de
// compteur d'echecs ni de verrouillage : portee par le RateLimiter Redis
// (securite_authentification.verrouillage).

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
        Schema::create('core_utilisateur', function (Blueprint $table) {
            $table->id();

            // NULL = compte groupe (admin_groupe, dirigeant_groupe) — ADR-L1-04.
            $table->foreignId('filiale_id')->nullable()->constrained('core_filiale');
            // NULL = commercial sans equipe. Colonne de la derivation d'equipe
            // (ADR-L0-11).
            $table->foreignId('equipe_id')->nullable()->constrained('core_equipe');

            $table->string('nom', 100);
            $table->string('prenom', 100);
            $table->string('email', 180); // unicite portee par un index sur lower(email), voir plus bas
            $table->string('telephone', 30)->nullable();
            $table->string('fonction', 100)->nullable();
            $table->string('password'); // hachage argon2id, jamais expose (CA-13)
            $table->boolean('deux_facteurs')->default(false); // EF-1.6 reporte, reserve R-02
            $table->decimal('taux_remise_max', 5, 2)->nullable();
            $table->boolean('actif')->default(true); // sa mise a false purge les jetons (securite_authentification)
            $table->timestampTz('derniere_connexion_at')->nullable();

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('equipe_id');
            $table->index('actif');
        });

        DB::statement('ALTER TABLE core_utilisateur ADD CONSTRAINT chk_utilisateur_taux_remise_max
                       CHECK (taux_remise_max IS NULL OR taux_remise_max BETWEEN 0 AND 100)');

        // Une equipe appartient a une filiale : un membre d'equipe en a donc
        // une (ARCHI-L1 § modele_donnees « core_utilisateur »).
        DB::statement('ALTER TABLE core_utilisateur ADD CONSTRAINT chk_utilisateur_equipe_filiale
                       CHECK (equipe_id IS NULL OR filiale_id IS NOT NULL)');

        // 'A@x.ci' et 'a@x.ci' seraient deux comptes sans cet index : unicite
        // insensible a la casse, l'email n'etant normalise qu'au FormRequest.
        // Deploiement 2026-12-11 (MariaDB n'a pas la syntaxe d'index fonctionnel de MySQL 8) :
        // colonne generee email_min sur MariaDB, index fonctionnel direct sur MySQL.
        $this->creerIndexUniqueFonctionnel('core_utilisateur', 'uq_utilisateur_email', [
            ['expr' => 'lower(email)', 'nom' => 'email_min', 'type' => 'string:180'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('core_utilisateur');
    }
};
