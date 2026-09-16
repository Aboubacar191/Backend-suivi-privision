<?php

// ARCHI-L2 § modele_donnees « core.activite » — docs/schema-donnees.md
// lignes 304-309. Nature Commerciale. TABLE LA PLUS VOLUMINEUSE DE L2.
//
// date_heure JAMAIS dans le futur (RG-10) : porte par la FormRequest et par
// Core\Services\EnregistrementActivite (mission separee), PAS par un CHECK —
// now() n'est pas immutable, PostgreSQL refuse un CHECK qui l'appelle.
//
// Modification libre pendant delai_modification_activite_heures (parametre
// filiale), puis correctif : le correctif est une NOUVELLE ligne portant
// correctif_de_id, la ligne d'origine n'est jamais ecrasee (RG-22).
//
// SUPPRESSION PHYSIQUE INTERDITE (RG-22).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.activite', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->foreignId('piste_id')->nullable()->constrained('core.piste'); // NULL = prospection amont (EF-5.7)
            $table->foreignId('tiers_id')->constrained('core.tiers');
            $table->foreignId('type_activite_id')->constrained('core.type_activite');

            $table->timestampTz('date_heure');
            $table->integer('duree_minutes')->nullable();
            $table->string('objet', 255);
            $table->text('compte_rendu')->nullable();

            $table->foreignId('auteur_id')->constrained('core.utilisateur');

            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();

            $table->foreignId('correctif_de_id')->nullable()->constrained('core.activite');

            $table->foreignId('created_by')->nullable()->constrained('core.utilisateur');
            $table->foreignId('updated_by')->nullable()->constrained('core.utilisateur');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('piste_id');
            $table->index('tiers_id');
            $table->index('type_activite_id');
            $table->index('auteur_id');
            $table->index('correctif_de_id');
            $table->index('created_by');
            $table->index('updated_by');
            $table->index('date_heure');
        });

        DB::statement('ALTER TABLE core.activite ADD CONSTRAINT chk_activite_correctif_pas_soi_meme
                       CHECK (correctif_de_id IS NULL OR correctif_de_id <> id)');

        DB::statement('ALTER TABLE core.activite ADD CONSTRAINT chk_activite_duree_minutes
                       CHECK (duree_minutes IS NULL OR duree_minutes > 0)');

        DB::statement('ALTER TABLE core.activite ADD CONSTRAINT chk_activite_coordonnees
                       CHECK ((latitude IS NULL) = (longitude IS NULL))');

        // Fil d'activites d'une piste, ecran le plus consulte.
        DB::statement('CREATE INDEX ix_activite_piste_date ON core.activite (piste_id, date_heure DESC)');

        // GET /activites ?du&au.
        DB::statement('CREATE INDEX ix_activite_filiale_date ON core.activite (filiale_id, date_heure DESC)');

        // L'activite peut exister SANS piste : l'acces par tiers ne peut donc
        // pas passer par la piste.
        DB::statement('CREATE INDEX ix_activite_tiers_date ON core.activite (tiers_id, date_heure DESC)');
    }

    public function down(): void
    {
        Schema::dropIfExists('core.activite');
    }
};
