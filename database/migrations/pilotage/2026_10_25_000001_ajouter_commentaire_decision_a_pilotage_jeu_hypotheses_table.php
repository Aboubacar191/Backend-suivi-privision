<?php

// Decision utilisateur du 25/10/2026 : resout AMB-L6-02 (« le motif du
// refus d'un jeu par le directeur general n'est conserve nulle part »).
// AMB-L6-02 posait exactement la question : « si le refus doit etre
// motive et le motif conserve, il faut une colonne au dictionnaire AVANT
// la premiere migration de L6 — apres, c'est une migration de plus sur
// une table gelee par trigger. » Reponse : oui, et voici cette migration
// de plus.
//
// NULLABLE, TEXT, SANS CONTRAINTE DE NON-VIDITE EN BASE : la FormRequest
// (Pilotage\Http\Requests\ValiderJeuHypothesesRequest) impose le
// caractere obligatoire UNIQUEMENT quand decision = 'rejete' — une regle
// conditionnelle sur un AUTRE champ du meme corps, hors de portee d'un
// CHECK simple et sans valeur ajoutee a l'imposer en base.
//
// TRIGGER trg_jeu_hypotheses_gel (migration 2026_09_23_000422, famille 1
// du gel, ADR-L6-05) INCHANGE : sa liste de colonnes gelees est NOMMEE et
// EXHAUSTIVE (libelle, dates, objectif_ca, taux_*, scenario,
// revision_de_id) — 'commentaire' n'y figure pas, exactement comme
// valide_par/valide_at qui restent eux aussi modifiables apres que
// OLD.statut ait quitte 'brouillon'. Aucune migration du trigger n'est
// necessaire : une colonne absente de sa liste n'est jamais geree.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pilotage_jeu_hypotheses', function (Blueprint $table) {
            $table->text('commentaire')->nullable()->after('valide_at');
        });
    }

    public function down(): void
    {
        Schema::table('pilotage_jeu_hypotheses', function (Blueprint $table) {
            $table->dropColumn('commentaire');
        });
    }
};
