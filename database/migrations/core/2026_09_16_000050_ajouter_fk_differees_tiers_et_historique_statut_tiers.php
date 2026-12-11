<?php

// ARCHI-L2 § modele_donnees « core_tiers » et « core_historique_statut_tiers ».
// Migration ALTER TABLE DISTINCTE, posee APRES la creation de core_contact,
// core_piste et core_devis, pour les colonnes qui creent un cycle de
// references :
//
//   - core_tiers.contact_facturation_id -> core_contact  (contact cree
//     apres tiers dans l'ordre impose — cycle tiers <-> contact)
//   - core_tiers.piste_origine_id       -> core_piste     (contrat,
//     "ces deux FK sont ajoutees par une migration ALTER TABLE DISTINCTE")
//   - core_tiers.devis_origine_id       -> core_devis     (idem)
//   - core_historique_statut_tiers.devis_id -> core_devis (meme
//     raisonnement : « historiques » precede « devis » dans l'ordre impose)
//
// Une FK declaree dans la migration de creation de ces tables echouerait sur
// une base vierge. C'est une contrainte d'ORDRE, pas de modele — signale
// dans le rapport de livraison.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core_tiers', function (Blueprint $table) {
            // Le contact doit appartenir AU MEME tiers — controle par la
            // FormRequest (exists filtre sur tiers_id) et re-verifie dans la
            // transaction du service, pas par une FK composite (mission
            // separee). ON DELETE RESTRICT : un contact de facturation ne se
            // supprime pas.
            $table->foreign('contact_facturation_id')
                ->references('id')->on('core_contact')
                ->onDelete('restrict');

            $table->foreign('piste_origine_id')
                ->references('id')->on('core_piste');

            $table->foreign('devis_origine_id')
                ->references('id')->on('core_devis');
        });

        Schema::table('core_historique_statut_tiers', function (Blueprint $table) {
            $table->foreign('devis_id')
                ->references('id')->on('core_devis');
        });
    }

    public function down(): void
    {
        Schema::table('core_historique_statut_tiers', function (Blueprint $table) {
            $table->dropForeign(['devis_id']);
        });

        Schema::table('core_tiers', function (Blueprint $table) {
            $table->dropForeign(['contact_facturation_id']);
            $table->dropForeign(['piste_origine_id']);
            $table->dropForeign(['devis_origine_id']);
        });
    }
};
