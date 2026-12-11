<?php

// Amendement MOA du 17/09/2026 (docs/decisions.md, derniere ligne) —
// API-L2.json /devis/{id}/reponse, schema ReponseDevisAvecBonAccord.
//
// core_devis.bon_accord_path varchar(255) NULL : reference du « bon pour
// accord » signe renvoye par le client a l'acceptation (EF-11.15), meme
// patron que pdf_path. Colonne deja decrite a docs/schema-donnees.md ligne
// 327 (« [A MIGRER] » leve par cette migration).
//
// La table core_devis (migration 2026_09_16_000049) est DEJA APPLIQUEE :
// on n'y touche pas, on cree une migration nouvelle (CLAUDE.md regle 5).
//
// AUCUNE AUTRE COLONNE NI TABLE N'EST CREEE PAR CET AMENDEMENT.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core_devis', function (Blueprint $table) {
            $table->string('bon_accord_path', 255)->nullable()->after('pdf_path');
        });
    }

    public function down(): void
    {
        Schema::table('core_devis', function (Blueprint $table) {
            $table->dropColumn('bon_accord_path');
        });
    }
};
