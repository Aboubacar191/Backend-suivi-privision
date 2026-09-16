<?php

// ARCHI-L2 § modele_donnees « core.affectation_piste » —
// docs/schema-donnees.md lignes 233-271. Objet [A MIGRER — validation MOA
// requise] VALIDE MOA le 14/09/2026 (docs/decisions.md), attendu en L2 :
// aucune validation en attente. Nature Commerciale. RG-02, EF-7.2, EF-7.6.
// C'est la table que estCoCommercial() interroge (docs/securite-droits.md).
//
// AUCUNE ligne n'est supprimee (RG-22, EF-7.6) : une reaffectation renseigne
// date_fin et cree une nouvelle ligne. date_fin est la SEULE colonne
// modifiable apres insertion.
//
// RG-02 « tous rattaches a la filiale de la piste » : controle par
// Core\Services\AffectationPiste (mission separee) et un test dedie, pas par
// une FK composite — core.utilisateur.filiale_id est nullable (comptes
// groupe), le UNIQUE (id, filiale_id) requis serait donc impossible a poser.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.affectation_piste', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->foreignId('piste_id')->constrained('core.piste');
            $table->foreignId('utilisateur_id')->constrained('core.utilisateur');

            $table->string('role', 15);

            $table->date('date_debut');
            $table->date('date_fin')->nullable(); // NULL = affectation active

            $table->foreignId('attribue_par')->constrained('core.utilisateur'); // EF-7.6, tracabilite
            $table->string('motif', 255)->nullable(); // motif de la reaffectation (EF-7.6)

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('piste_id');
            $table->index('utilisateur_id');
            $table->index('attribue_par');
            $table->index('created_by');
            $table->index('updated_by');
        });

        DB::statement("ALTER TABLE core.affectation_piste ADD CONSTRAINT chk_affectation_piste_role
                       CHECK (role IN ('porteur','co_commercial'))");

        DB::statement('ALTER TABLE core.affectation_piste ADD CONSTRAINT chk_affectation_piste_dates
                       CHECK (date_fin IS NULL OR date_fin >= date_debut)');

        // Un utilisateur n'a qu'un role actif par piste.
        DB::statement('CREATE UNIQUE INDEX uq_affectation_piste_active
                       ON core.affectation_piste (piste_id, utilisateur_id)
                       WHERE date_fin IS NULL');

        // EXACTEMENT un porteur actif (RG-02).
        DB::statement("CREATE UNIQUE INDEX uq_affectation_piste_porteur
                       ON core.affectation_piste (piste_id)
                       WHERE role = 'porteur' AND date_fin IS NULL");

        // « mes pistes ».
        DB::statement('CREATE INDEX ix_affectation_piste_utilisateur_actif
                       ON core.affectation_piste (utilisateur_id) WHERE date_fin IS NULL');

        // Derivation de l'equipe d'une piste — index qui rend tenable
        // PistePolicy::view (docs/securite-droits.md lignes 100-103).
        DB::statement('CREATE INDEX ix_affectation_piste_piste_actif
                       ON core.affectation_piste (piste_id) WHERE date_fin IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('core.affectation_piste');
    }
};
