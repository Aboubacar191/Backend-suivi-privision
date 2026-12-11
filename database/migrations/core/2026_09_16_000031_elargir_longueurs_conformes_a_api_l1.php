<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE core_filiale MODIFY COLUMN telephone varchar(40) NULL');
        DB::statement('ALTER TABLE core_utilisateur MODIFY COLUMN telephone varchar(40) NULL');
        DB::statement('ALTER TABLE core_utilisateur MODIFY COLUMN fonction varchar(120) NULL');
        DB::statement('ALTER TABLE core_origine_contact MODIFY COLUMN libelle varchar(120) NOT NULL');
        DB::statement('ALTER TABLE core_fonction_decisionnelle MODIFY COLUMN libelle varchar(120) NOT NULL');
        DB::statement('ALTER TABLE core_categorie_solution MODIFY COLUMN libelle varchar(120) NOT NULL');
        DB::statement('ALTER TABLE core_motif_perte MODIFY COLUMN libelle varchar(120) NOT NULL');
        DB::statement('ALTER TABLE core_type_activite MODIFY COLUMN libelle varchar(120) NOT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE core_filiale MODIFY COLUMN telephone varchar(30) NULL');
        DB::statement('ALTER TABLE core_utilisateur MODIFY COLUMN telephone varchar(30) NULL');
        DB::statement('ALTER TABLE core_utilisateur MODIFY COLUMN fonction varchar(100) NULL');
        DB::statement('ALTER TABLE core_origine_contact MODIFY COLUMN libelle varchar(100) NOT NULL');
        DB::statement('ALTER TABLE core_fonction_decisionnelle MODIFY COLUMN libelle varchar(100) NOT NULL');
        DB::statement('ALTER TABLE core_categorie_solution MODIFY COLUMN libelle varchar(100) NOT NULL');
        DB::statement('ALTER TABLE core_motif_perte MODIFY COLUMN libelle varchar(100) NOT NULL');
        DB::statement('ALTER TABLE core_type_activite MODIFY COLUMN libelle varchar(100) NOT NULL');
    }
};
