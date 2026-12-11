<?php

// Audit du 2026-12-02, decision utilisateur explicite — RG-10 revoquee (une
// activite peut desormais etre planifiee dans le futur) a fait apparaitre un
// besoin reel : pouvoir ANNULER une activite planifiee en cas d'imprevu.
// core_activite ne portait AUCUNE colonne de statut (docs/schema-donnees.md
// § activite) et le modele interdit explicitement tout SoftDeletes (RG-22) :
// l'annulation ne peut donc PAS etre une suppression, meme logique. Colonne
// ADDITIVE (CLAUDE.md regle 5) : 'statut', vocabulaire ALIGNE sur
// suivi_action_suivi (realisee/annulee), PAS sur l'ancien
// 'termine'/'annule' du formulaire frontend (jamais un vrai contrat API).
//
// Backfill IDEMPOTENT dans la MEME migration : chaque ligne existante recoit
// le statut qu'elle aurait recu a l'ecriture si cette colonne avait deja
// existe (passee -> realisee, future -> planifiee) — AUCUNE ligne existante
// n'a jamais ete annulee, la colonne motif_annulation n'existait pas non
// plus avant cette migration.
//
// AUCUN CHECK n'impose motif_annulation renseigne quand statut='annulee' :
// regle de gestion portee par Modules\Core\Services\EnregistrementActivite,
// pas par la base (meme patron que AMB-L3-03, suivi_action_suivi).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core_activite', function (Blueprint $table): void {
            $table->string('statut', 10)->default('planifie')->after('date_heure');
            $table->text('motif_annulation')->nullable()->after('statut');
        });

        DB::statement("ALTER TABLE core_activite ADD CONSTRAINT chk_core_activite_statut
                       CHECK (statut IN ('planifie','realisee','annulee'))");

        DB::statement("UPDATE core_activite
                       SET statut = CASE WHEN date_heure > NOW() THEN 'planifie' ELSE 'realisee' END");
    }

    public function down(): void
    {
        Schema::table('core_activite', function (Blueprint $table): void {
            $table->dropColumn(['statut', 'motif_annulation']);
        });
    }
};
