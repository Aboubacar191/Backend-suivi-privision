<?php

// ARCHI-L6 § modele_donnees « pilotage.hypothese_ligne » —
// docs/schema-donnees.md ligne 585-586. EF-P6.1, EF-P6.2, RG-P18, RG-P19.
// Nature Commerciale.
//
// SOMME DES PARTS = 1,0000 : contrainte d'AGREGAT sur N lignes, donc
// IMPOSSIBLE en CHECK (ADR-L5-04, meme raisonnement que RG-P06). Portee par
// Pilotage\Services\AgregatJeuHypotheses (mission separee) A CHAQUE ECRITURE
// de l'agregat, verifiee en DIX-MILLIEMES ENTIERS.
//
// AUCUNE FK vers le schema suivi : le ticket moyen est une HYPOTHESE saisie
// (CDC § 6.1), pas un prix de catalogue (suivi.article). AUCUNE COLONNE
// ticket_moyen_observe : la valeur observee (EF-P6.8) est DERIVEE
// (ADR-L6-03).
//
// GEL (ADR-L6-05) : trigger trg_hypothese_ligne_gel, pose par la migration
// 2026_09_23_000423, en fin de plage — aucun INSERT/UPDATE/DELETE lorsque
// le jeu parent n'est pas en 'brouillon'.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pilotage.hypothese_ligne', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filiale_id')->constrained('core.filiale');

            $table->foreignId('jeu_id')->constrained('pilotage.jeu_hypotheses');
            $table->foreignId('ligne_offre_id')->constrained('pilotage.ligne_offre');

            $table->decimal('part', 5, 4);
            $table->bigInteger('ticket_moyen');

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('jeu_id');
            $table->index('ligne_offre_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        // Deux lignes pour la meme ligne d'offre rendraient la somme des
        // parts vraie et la cascade fausse.
        DB::statement('CREATE UNIQUE INDEX uq_hypothese_ligne ON pilotage.hypothese_ligne (jeu_id, ligne_offre_id)');

        // Une ligne d'offre a part nulle n'a rien a faire dans le jeu.
        // Borne haute a 1 inclus (une filiale mono-ligne).
        DB::statement('ALTER TABLE pilotage.hypothese_ligne ADD CONSTRAINT chk_hypothese_ligne_part
                       CHECK (part > 0 AND part <= 1)');

        // Diviseur de la cascade (affaires = objectif_ligne / ticket_moyen) :
        // le CHECK rend la division par zero impossible en base.
        DB::statement('ALTER TABLE pilotage.hypothese_ligne ADD CONSTRAINT chk_hypothese_ligne_ticket_moyen
                       CHECK (ticket_moyen > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('pilotage.hypothese_ligne');
    }
};
