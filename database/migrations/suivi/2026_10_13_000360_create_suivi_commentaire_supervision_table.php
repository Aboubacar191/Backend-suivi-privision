<?php

// Mission BACKEND-suivi (13/10/2026), Partie 2 — suivi_commentaire_supervision,
// docs/schema-donnees.md ligne 538-539 : « piste_id FK, auteur_id FK, texte,
// date ». Fonctionnalite DOCUMENTEE mais JAMAIS IMPLEMENTEE avant cette
// migration (verifie : aucun modele/controleur/route/migration prealable,
// `find app/Modules -iname "*CommentaireSupervision*"` ne rendait rien).
// 'commentaire_supervision' est DEJA un type legal de core_notification.type
// (CHECK de 2026_09_24_000054_create_core_notification_table.php) et DEJA
// dans la matrice de canal de Modules\Core\Services\EmissionNotification
// (['application', 'email']) — cette migration cree la table elle-meme,
// sans toucher ni a l'une ni a l'autre.
//
// filiale_id DENORMALISE depuis core_piste (celle du commentaire, jamais
// celle de l'auteur dirigeant_groupe dont filiale_id est NULL) : MEME
// CONVENTION que suivi_action_suivi (2026_09_17_000260), qui denormalise
// deja filiale_id a cote de piste_id pour les memes raisons de cloisonnement
// (Global Scope de nature Commerciale applique directement sur cette table,
// sans jointure vers core_piste a chaque lecture).
//
// DECISION SIGNALEE (schema documente dit « date », pas « created_at ») :
// timestampsTz() standard Laravel est utilise ICI PLUTOT QU'UNE COLONNE
// 'date' DISTINCTE. Le dictionnaire documente une table a QUATRE colonnes
// metier (piste_id, auteur_id, texte, date) sans mentionner created_at/
// updated_at separement (a la difference de core_notification, qui les
// cite explicitement a la fin de son tableau) : la lecture retenue est que
// 'date' DESIGNE LA DATE DE PUBLICATION, c'est-a-dire created_at au sens de
// la convention Laravel standard du projet (CLAUDE.md : « Horodatage :
// created_at / updated_at »), PAS UNE TROISIEME COLONNE REDONDANTE. Un
// commentaire de supervision n'est jamais modifie (RG-22, journal
// append-only, pas de methode update() ni delete() prevue) : updated_at
// reste donc toujours egal a created_at en pratique, mais est conserve par
// coherence avec le reste du projet plutot que d'etre omis par exception.
// A CONFIRMER — voir rapport de livraison de cette mission si une colonne
// 'date' distincte s'averait realellement voulue par la MOA.
//
// AUCUNE SUPPRESSION PHYSIQUE PREVUE (RG-22) : c'est un journal, aucune
// methode destroy() n'est cablee cote service/controleur ni ici.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suivi_commentaire_supervision', function (Blueprint $table) {
            $table->id();

            $table->foreignId('filiale_id')->constrained('core_filiale');
            $table->foreignId('piste_id')->constrained('core_piste');
            $table->foreignId('auteur_id')->constrained('core_utilisateur');

            $table->text('texte');

            $table->timestampsTz();

            $table->index('filiale_id');
            $table->index('piste_id');
            $table->index('auteur_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suivi_commentaire_supervision');
    }
};
