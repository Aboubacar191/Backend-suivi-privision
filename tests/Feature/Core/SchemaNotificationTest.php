<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ARCHI-L7 § ADR-L7-01 — preuve SQL, contre MySQL reel, que
 * core_notification existe TELLE QU'ECRITE au dictionnaire
 * (docs/schema-donnees.md lignes 374-426).
 */
class SchemaNotificationTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private const QUATORZE_COLONNES = [
        'id',
        'filiale_id',
        'destinataire_id',
        'type',
        'canal',
        'titre',
        'message',
        'objet_type',
        'objet_id',
        'statut_envoi',
        'envoye_at',
        'lu_at',
        'created_at',
        'updated_at',
    ];

    /** @var list<string> */
    private const QUATORZE_TYPES = [
        'affectation_compte',
        'affectation_piste',
        'action_assignee',
        'devis_a_valider',
        'devis_valide',
        'devis_rejete',
        'conversion_a_valider',
        'commentaire_supervision',
        'action_echeance_proche',
        'action_en_retard',
        'piste_dormante',
        'devis_validite_proche',
        'score_perime',
        'statut_periode_degrade',
    ];

    public function test_la_table_existe_dans_le_schema_core_avec_ses_quatorze_colonnes(): void
    {
        $lignes = DB::select(
            "SELECT COLUMN_NAME AS column_name FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'core_notification'"
        );

        $obtenues = array_map(fn (object $ligne): string => $ligne->column_name, $lignes);

        $attendues = self::QUATORZE_COLONNES;
        sort($attendues);
        sort($obtenues);

        $this->assertSame($attendues, $obtenues);
        $this->assertCount(14, $obtenues);
    }

    public function test_les_trois_contraintes_de_table_documentees_existent(): void
    {
        $lignes = DB::select(
            "SELECT tc.CONSTRAINT_NAME AS conname
             FROM information_schema.TABLE_CONSTRAINTS tc
             WHERE tc.TABLE_SCHEMA = DATABASE()
               AND tc.TABLE_NAME = 'core_notification'
               AND tc.CONSTRAINT_TYPE = 'CHECK'"
        );

        $noms = array_map(fn (object $ligne): string => $ligne->conname, $lignes);
        sort($noms);

        $attendues = [
            'chk_notification_canal',
            'chk_notification_envoyee_a_date',
            'chk_notification_lu_application_seule',
            'chk_notification_objet_coherent',
            'chk_notification_statut_envoi',
            'chk_notification_type',
        ];
        sort($attendues);

        foreach (['chk_notification_objet_coherent', 'chk_notification_envoyee_a_date', 'chk_notification_lu_application_seule'] as $nomAttendu) {
            $this->assertContains($nomAttendu, $noms);
        }

        $this->assertSame($attendues, $noms, 'Six CHECK attendus au total (trois de colonne, trois de table).');
    }

    public function test_le_check_de_type_porte_exactement_quatorze_valeurs(): void
    {
        $ligne = DB::selectOne(
            "SELECT cc.CHECK_CLAUSE AS definition
             FROM information_schema.CHECK_CONSTRAINTS cc
             JOIN information_schema.TABLE_CONSTRAINTS tc
               ON tc.CONSTRAINT_SCHEMA = cc.CONSTRAINT_SCHEMA
              AND tc.CONSTRAINT_NAME = cc.CONSTRAINT_NAME
             WHERE tc.TABLE_SCHEMA = DATABASE()
               AND tc.TABLE_NAME = 'core_notification'
               AND cc.CONSTRAINT_NAME = 'chk_notification_type'"
        );

        $this->assertNotNull($ligne);

        preg_match_all("/'([a-z_]+)'/", str_replace("\\'", "'", $ligne->definition), $correspondances);
        $valeurs = $correspondances[1];

        $attendues = self::QUATORZE_TYPES;
        sort($attendues);
        sort($valeurs);

        $this->assertSame($attendues, $valeurs);
        $this->assertCount(14, $valeurs, 'seuils_qualite.types_de_notification_en_base attend exactement quatorze valeurs.');
    }

    public function test_les_cinq_index_documentes_existent_en_plus_de_la_cle_primaire(): void
    {
        $lignes = DB::select(
            "SELECT DISTINCT INDEX_NAME AS indexname
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'core_notification'"
        );

        $noms = array_map(fn (object $ligne): string => $ligne->indexname, $lignes);

        $this->assertContains('ix_notification_non_lue', $noms);
        $this->assertContains('ix_notification_a_envoyer', $noms);

        // Cle primaire + cinq index documentes = six relations d'index au total.
        $this->assertCount(6, $noms);
    }
}
