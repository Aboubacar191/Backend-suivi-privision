<?php

// ARCHI-L7 § ADR-L7-01 — core.notification, docs/schema-donnees.md lignes
// 374-426. Bloc [A MIGRER], VALIDE MOA le 14/09/2026 parmi les huit objets
// d'ADR-L0-07 (docs/decisions.md ligne 15) : le marqueur documente un etat
// d'avancement, pas une validation en attente. L4 avait renonce a emettre
// ses trois notifications de circuit en s'interdisant d'inventer la table
// (« la bonne decision », ADR-L7-01) ; L6 a reconduit ce choix ; L7 migre
// la table TELLE QU'ECRITE AU DICTIONNAIRE, sans un caractere de plus.
//
// ECART SIGNALE, NON PROPAGE (mission L7a) : ARCHI-L7 annonce SEIZE
// colonnes dans sa prose (_ce_que_cette_decision_engage, ADR-L7-01,
// seuils_qualite.tables_creees_par_L7). Compte REEL sur le dictionnaire
// (docs/schema-donnees.md lignes 377-391 : treize lignes de tableau, la
// derniere portant deux colonnes created_at/updated_at) : QUATORZE colonnes
// exactement -- id, filiale_id, destinataire_id, type, canal, titre,
// message, objet_type, objet_id, statut_envoi, envoye_at, lu_at,
// created_at, updated_at. C'est une erreur de comptage de ce contrat, du
// meme ordre que celle qu'il a lui-meme signalee et corrigee pour le CHECK
// de type (« quinze » annonces en prose par ARCHI-L6, quatorze reels) : je
// la signale ici et je ne la recopie pas en ajoutant deux colonnes qui
// n'existent nulle part au dictionnaire (CLAUDE.md : « inventer une colonne
// absente de docs/schema-donnees.md » est interdit).
//
// ECART SIGNALE SUR LES INDEX, MEME PRINCIPE : ARCHI-L7 §
// seuils_qualite.index_de_core_notification annonce CINQ relations
// (cle primaire + quatre). Le dictionnaire (lignes 398-401) documente TROIS
// index simples/composites sur une seule ligne separee par des virgules
// (filiale_id ; destinataire_id ; (objet_type, objet_id) -- meme
// convention d'ecriture que core.affectation_piste ligne 257 et
// core.demande_attribution ligne 477, ou chaque terme separe par une
// virgule est un index a part entiere) PLUS deux index partiels nommes
// (ix_notification_non_lue, ix_notification_a_envoyer), soit CINQ index
// non-PK, SIX relations au total avec la cle primaire. Les cinq index du
// dictionnaire sont tous poses ci-dessous ; aucun n'est omis pour faire
// correspondre le compte du contrat.
//
// AUCUN created_by / updated_by (derogation ecrite du dictionnaire, note
// sous le tableau) : une notification est produite par un mecanisme
// systeme (Core\Services\EmissionNotification), pas par un auteur metier ;
// l'auteur du fait declencheur reste dans core.journal_audit.
//
// objet_type / objet_id SONT OPAQUES (ADR-L7-01, seuils
// references_de_module_dans_core et occurrences_de_morphTo_dans_app, tous
// deux a zero) : AUCUNE FK, AUCUN morphTo. Ils designent des objets de
// suivi ET de pilotage depuis une table de core ; resoudre le lien
// romprait l'installation « Pilocom seul » ou « CRM seul ».
//
// SUPPRESSION PHYSIQUE AUTORISEE ET PLANIFIEE (ADR-L7-06,
// core:purger-notifications) : notification n'est PAS dans la liste de
// CLAUDE.md article 4 (piste, activite, devis, evaluation) ni dans « ce que
// le schema interdit » de docs/schema-donnees.md. Aucune colonne deleted_at
// n'est ajoutee : ADR-L7-06 est un DELETE physique, encadre et journalise.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.notification', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core.filiale');
            $table->foreignId('destinataire_id')->constrained('core.utilisateur');

            $table->string('type', 40);
            $table->string('canal', 12);

            $table->string('titre', 150);
            $table->text('message');

            // Lien polymorphe OPAQUE (meme motif que core.document) : ni FK,
            // ni morphTo. Aucun CHECK sur objet_type au dictionnaire : la
            // liste fermee des valeurs vit dans le code appelant, pas en
            // base (ADR-L7-01, inconvenient assume de l'option retenue).
            $table->string('objet_type', 60)->nullable();
            $table->bigInteger('objet_id')->nullable();

            $table->string('statut_envoi', 12)->default('en_attente');

            $table->timestampTz('envoye_at')->nullable();
            $table->timestampTz('lu_at')->nullable();

            $table->timestampsTz();

            // Les trois index simples documentes (docs/schema-donnees.md
            // ligne 399), poses separement -- meme convention que
            // core.affectation_piste et core.demande_attribution.
            $table->index('filiale_id');
            $table->index('destinataire_id');
            $table->index(['objet_type', 'objet_id']);
        });

        // Colonnes CHECK, documentees en ligne dans le tableau du
        // dictionnaire (lignes 382, 383, 388).
        DB::statement("ALTER TABLE core.notification ADD CONSTRAINT chk_notification_type
                       CHECK (type IN (
                           'affectation_compte','affectation_piste','action_assignee',
                           'devis_a_valider','devis_valide','devis_rejete',
                           'conversion_a_valider','commentaire_supervision',
                           'action_echeance_proche','action_en_retard','piste_dormante',
                           'devis_validite_proche','score_perime','statut_periode_degrade'
                       ))");

        DB::statement("ALTER TABLE core.notification ADD CONSTRAINT chk_notification_canal
                       CHECK (canal IN ('application','email'))");

        DB::statement("ALTER TABLE core.notification ADD CONSTRAINT chk_notification_statut_envoi
                       CHECK (statut_envoi IN ('en_attente','envoyee','echouee'))");

        // TROIS contraintes de TABLE, exactement celles listees sous
        // « Contraintes de table » (docs/schema-donnees.md lignes 393-396).
        // C'est ce nombre-la que seuils_qualite.types_de_notification_en_base
        // et la prose du contrat appellent « trois CHECK » -- pas le total
        // des CHECK de la table, qui en compte six avec ceux des colonnes.
        DB::statement('ALTER TABLE core.notification ADD CONSTRAINT chk_notification_objet_coherent
                       CHECK ((objet_type IS NULL) = (objet_id IS NULL))');

        DB::statement("ALTER TABLE core.notification ADD CONSTRAINT chk_notification_envoyee_a_date
                       CHECK (statut_envoi <> 'envoyee' OR envoye_at IS NOT NULL)");

        DB::statement("ALTER TABLE core.notification ADD CONSTRAINT chk_notification_lu_application_seule
                       CHECK (canal <> 'email' OR lu_at IS NULL)");

        // Compteur de non-lues, sollicite a chaque ecran (docs/schema-donnees.md ligne 400).
        DB::statement('CREATE INDEX ix_notification_non_lue
                       ON core.notification (destinataire_id, created_at DESC)
                       WHERE lu_at IS NULL');

        // File d'envoi du canal email (docs/schema-donnees.md ligne 401).
        DB::statement("CREATE INDEX ix_notification_a_envoyer
                       ON core.notification (created_at)
                       WHERE statut_envoi = 'en_attente'");
    }

    public function down(): void
    {
        Schema::dropIfExists('core.notification');
    }
};
