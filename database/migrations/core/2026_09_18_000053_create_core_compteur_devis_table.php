<?php

// ARCHI-L4 § modele_donnees « core_compteur_devis » —
// docs/schema-donnees.md lignes 334-372. Bloc [A MIGRER], VALIDE MOA le
// 14/09/2026. Sert RG-32 et RIEN D'AUTRE : sequence de numerotation des
// devis, SANS TROU, par filiale et par annee.
//
// PLACEMENT DANS core, PAS DANS suivi (ADR-L4-02) : la table appartient au
// schema core dans le dictionnaire. La creer depuis database/migrations/
// suivi/ la ferait disparaitre d'une installation « Pilocom seul », ou le
// dictionnaire la declare presente.
//
// NI bigserial NI SEQUENCE POSTGRESQL (ADR-L0-10, ADR-L4-02) : une sequence
// n'est pas transactionnelle, un ROLLBACK y laisse un trou. La colonne
// UNIQUE (filiale_id, annee) EST la ligne de verrouillage — protocole
// SELECT ... FOR UPDATE dans Suivi\Services\NumerotationDevis (mission
// separee), MESURE le 17/09/2026 : 120 numeros contigus sous 50 processus
// concurrents dont 30 ROLLBACK, aucun trou, aucun doublon.
//
// DEROGATION ECRITE (schema lignes 369-372, ARCHI-L4 seuils_qualite.
// tables_de_L4_sans_filiale_id) : PAS de created_by / updated_by, et le
// trait AppartientAFiliale NE S'APPLIQUE PAS a cette table — elle est lue
// par un service systeme, sous verrou, hors contexte utilisateur. Un Global
// Scope ferait echouer l'allocation pour un compte a perimetre partiel,
// silencieusement, en rendant zero ligne la ou il fallait verrouiller.
//
// AUCUN MODELE ELOQUENT : acces exclusif par Query Builder, dans
// Suivi\Services\NumerotationDevis, sous transaction et sous verrou.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_compteur_devis', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->smallInteger('annee');
            $table->integer('dernier_numero')->default(0);

            $table->timestampsTz();
        });

        DB::statement('ALTER TABLE core_compteur_devis ADD CONSTRAINT uq_compteur_devis_filiale_annee
                       UNIQUE (filiale_id, annee)');

        DB::statement('ALTER TABLE core_compteur_devis ADD CONSTRAINT chk_compteur_devis_annee
                       CHECK (annee BETWEEN 2000 AND 2999)');

        DB::statement('ALTER TABLE core_compteur_devis ADD CONSTRAINT chk_compteur_devis_dernier_numero
                       CHECK (dernier_numero >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('core_compteur_devis');
    }
};
