<?php

// ARCHI-L3 § AMB-L3-03 — RESOLU (arbitrage rendu, mission BACKEND-L3b) :
// une action_suivi doit toujours se rattacher a une piste OU a une
// affectation (au moins l'une des deux). La garde etait jusqu'ici purement
// APPLICATIVE (FormRequest + Suivi\Services\ActionSuivi), donc contournable
// par un seeder ou une commande qui insere directement en base.
//
// MIGRATION NOUVELLE (regle 5 de CLAUDE.md — une migration appliquee ne se
// modifie jamais) : la migration de creation de suivi.action_suivi
// (2026_09_17_000260) est deja appliquee. Coherence avec RG-27 et RG-28, deja
// portees par la base dans les migrations de suivi.affectation_compte et
// suivi.demande_attribution de ce meme lot.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            'ALTER TABLE suivi.action_suivi ADD CONSTRAINT chk_action_suivi_piste_ou_affectation
             CHECK (piste_id IS NOT NULL OR affectation_id IS NOT NULL)'
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE suivi.action_suivi DROP CONSTRAINT chk_action_suivi_piste_ou_affectation');
    }
};
