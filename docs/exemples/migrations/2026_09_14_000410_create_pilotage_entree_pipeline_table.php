<?php

// Migration de référence module pilotage.
// Réf. CDC Pilocom : EF-P3.4, RG-P03, RG-P04, RG-P11.
// NOTE : la seule FK sortante autorisée pointe vers core. Jamais vers suivi.
//
// NOTE — QA-L0 (BUG-01) : ce fichier est un GABARIT, hors du chemin exécutable
// de php artisan migrate. Il revient au lot L5 (docs/lots.md). Voir le README
// de ce dossier pour le détail. Ne pas le redéplacer dans database/migrations
// sans créer au préalable les tables parentes qu'il référence
// (pilotage.ligne_offre, pilotage.bareme_entree, pilotage.etape_bareme,
// core.piste, core.utilisateur).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pilotage.entree_pipeline', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filiale_id')->constrained('core.filiale');

            // Une seule entrée par piste, jamais rejouée (RG-P04).
            $table->foreignId('piste_id')->unique()->constrained('core.piste');
            $table->foreignId('ligne_offre_id')->constrained('pilotage.ligne_offre');
            $table->date('date_entree');

            // Barème et étape retenus, conservés pour audit du calcul.
            $table->foreignId('bareme_id')->constrained('pilotage.bareme_entree');
            $table->foreignId('etape_bareme_id')->constrained('pilotage.etape_bareme');
            $table->enum('concurrence_a_entree', ['oui', 'non', 'inconnu']);

            // Figés à l'entrée : ni le barème ni la concurrence ne les recalculent.
            $table->decimal('probabilite_base', 5, 4);
            $table->decimal('plafond', 5, 4);

            // Remplacé par le total du devis dès l'émission de l'offre (RG-P11).
            $table->bigInteger('montant_estime');

            $table->foreignId('corrige_par')->nullable()->constrained('core.utilisateur');
            $table->string('motif_correction', 300)->nullable(); // EF-P3.6

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            // Horodatage avec fuseau (ARCHI-L0 standards.format_date : stockage
            // timestamptz en UTC — groupe multi-pays, zone UEMOA). timestamps()
            // produirait "timestamp without time zone" : proscrit (QA-L0 BUG-06).
            $table->timestampsTz();

            $table->index(['filiale_id', 'ligne_offre_id']);
        });

        DB::statement('ALTER TABLE pilotage.entree_pipeline ADD CONSTRAINT chk_entree_probas
                       CHECK (probabilite_base > 0 AND probabilite_base < 1
                              AND plafond > 0 AND plafond <= 1
                              AND plafond >= probabilite_base)');
    }

    public function down(): void
    {
        Schema::dropIfExists('pilotage.entree_pipeline');
    }
};
