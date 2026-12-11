<?php

// Mission BI dirigeant_groupe, 14/10/2026, decision utilisateur explicite
// (voir docs/decisions.md) — core_filiale n'a aucune colonne pour la ville
// du siege, requise par les deux captures d'ecran de reference
// (capture_groupe_filiales.png, capture_groupe_detail_filiale.png). Colonne
// ADDITIVE, NULLABLE : aucune migration deja appliquee n'est modifiee
// (CLAUDE.md regle 5), API-L1.json schemas Filiale/EcritureFiliale/
// EcritureFilialePartielle l'exposent desormais en lecture ET en ecriture.
//
// Backfill IDEMPOTENT dans la MEME migration (DML apres DDL, meme patron
// que database/migrations/core/2026_09_16_000031_elargir_longueurs_
// conformes_a_api_l1.php) : l'unique filiale de demonstration de la base de
// dev (code='DEMO26') recoit ville='Abidjan'. Le WHERE ville IS NULL
// protege une valeur deja renseignee par un utilisateur : cette migration
// ne l'ecrase jamais. Absente en production (aucune filiale 'DEMO26'
// n'existe hors des bases de dev) : l'UPDATE ne touche alors aucune ligne.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core_filiale', function (Blueprint $table): void {
            $table->string('ville', 100)->nullable()->after('pays');
        });

        DB::table('core_filiale')
            ->where('code', 'DEMO26')
            ->whereNull('ville')
            ->update(['ville' => 'Abidjan']);
    }

    public function down(): void
    {
        Schema::table('core_filiale', function (Blueprint $table): void {
            $table->dropColumn('ville');
        });
    }
};
