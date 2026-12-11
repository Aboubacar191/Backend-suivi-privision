<?php

// SPEC-DEVIS-2026-0001 (recherche croisant EN 16931, UBL Quotation, mentions
// legales B2B francaises et FNE Cote d'Ivoire) — extension de
// suivi_modele_devis pour une personnalisation plus fine du PDF de devis par
// filiale (ecran 95 « Modele de devis »).
//
// MIGRATION PUREMENT ADDITIVE : AUCUNE COLONNE EXISTANTE N'EST TOUCHEE, AUCUNE
// LIGNE EXISTANTE N'EST REECRITE. Les HUIT colonnes ajoutees sont soit
// NULLABLE (couleur_principale, cachet_path, intitule_document,
// cles_conditions_commerciales, libelles_colonnes), soit NOT NULL AVEC UN
// DEFAUT DE true (afficher_sous_totaux_sections, afficher_montant_lettres,
// afficher_signature_commercial) — CE DEFAUT EST CHOISI PRECISEMENT POUR QUE
// TOUTE LIGNE DEJA EN BASE, ET TOUTE FUTURE LIGNE SANS REGLAGE EXPLICITE,
// CONTINUE D'AFFICHER EXACTEMENT CE QU'ELLE AFFICHE AUJOURD'HUI : les trois
// blocs du gabarit (sous-totaux de section, montant en toutes lettres,
// signature du commercial) restent visibles par defaut, comme avant cette
// migration.
//
// cachet_path : MEME REGIME EXACT QUE logo_path (et pdf_path, bon_accord_path,
// ET-09) — fichier sur le disque prive 'local', jamais servi statiquement,
// jamais expose en clair dans une Resource (voir
// Modules\Suivi\Http\Resources\ModeleDevisResource, cachet_url signee).
//
// cles_conditions_commerciales / libelles_colonnes : jsonb, nullable. Le
// DEFAUT APPLIQUE QUAND LA COLONNE VAUT null N'EST PAS PORTE PAR LA BASE :
// c'est une responsabilite du moteur de rendu
// (Modules\Suivi\Services\GenerationPdfDevis), pas de la colonne — une
// colonne qui porterait elle-meme un defaut JSON figerait ce defaut au moment
// de la migration, la ou le code doit pouvoir le faire evoluer sans nouvelle
// migration.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suivi_modele_devis', function (Blueprint $table) {
            $table->string('couleur_principale', 7)->nullable();
            $table->string('cachet_path')->nullable();
            $table->string('intitule_document', 60)->nullable();
            $table->json('cles_conditions_commerciales')->nullable();
            $table->json('libelles_colonnes')->nullable();
            $table->boolean('afficher_sous_totaux_sections')->default(true);
            $table->boolean('afficher_montant_lettres')->default(true);
            $table->boolean('afficher_signature_commercial')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('suivi_modele_devis', function (Blueprint $table) {
            $table->dropColumn([
                'couleur_principale',
                'cachet_path',
                'intitule_document',
                'cles_conditions_commerciales',
                'libelles_colonnes',
                'afficher_sous_totaux_sections',
                'afficher_montant_lettres',
                'afficher_signature_commercial',
            ]);
        });
    }
};
