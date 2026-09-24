<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ARCHI-L7 § ADR-L7-01 — preuve SQL, contre PostgreSQL reel, que
 * core.notification existe TELLE QU'ECRITE au dictionnaire
 * (docs/schema-donnees.md lignes 374-426). Sur le modele de
 * tests/Feature/Pilotage/SchemaPilotageTest.php : TRIE LES DEUX COTES AVANT
 * DE COMPARER (une comparaison d'ordre non garanti a rendu ce genre de test
 * intermittent une fois sur ce projet).
 *
 * ECART SIGNALE (mission L7a) : cette preuve etablit QUATORZE colonnes, pas
 * SEIZE comme l'annonce la prose du contrat ARCHI-L7 (_ce_que_cette_decision_
 * engage, seuils_qualite.tables_creees_par_L7) — voir le commentaire de la
 * migration database/migrations/core/2026_09_24_000054_create_core_notification_table.php.
 * Elle etablit aussi CINQ index non-PK (donc six relations avec la cle
 * primaire), la prose du contrat en annoncant quatre (cinq relations).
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
            "SELECT column_name FROM information_schema.columns
             WHERE table_schema = 'core' AND table_name = 'notification'"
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
            "SELECT conname FROM pg_constraint c
             JOIN pg_namespace n ON n.oid = c.connamespace
             WHERE n.nspname = 'core' AND c.conrelid = 'core.notification'::regclass AND c.contype = 'c'"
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

        // Les trois "de table" documentees explicitement au dictionnaire
        // (lignes 393-396) sont un SOUS-ENSEMBLE des six CHECK reels (trois
        // de plus sont documentees en ligne dans le tableau des colonnes).
        foreach (['chk_notification_objet_coherent', 'chk_notification_envoyee_a_date', 'chk_notification_lu_application_seule'] as $nomAttendu) {
            $this->assertContains($nomAttendu, $noms);
        }

        $this->assertSame($attendues, $noms, 'Six CHECK attendus au total (trois de colonne, trois de table).');
    }

    public function test_le_check_de_type_porte_exactement_quatorze_valeurs(): void
    {
        $ligne = DB::selectOne(
            "SELECT pg_get_constraintdef(oid) AS definition FROM pg_constraint
             WHERE conname = 'chk_notification_type' AND conrelid = 'core.notification'::regclass"
        );

        $this->assertNotNull($ligne);

        preg_match_all("/'([^']+)'/", $ligne->definition, $correspondances);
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
            "SELECT indexname FROM pg_indexes WHERE schemaname = 'core' AND tablename = 'notification'"
        );

        $noms = array_map(fn (object $ligne): string => $ligne->indexname, $lignes);

        $this->assertContains('ix_notification_non_lue', $noms);
        $this->assertContains('ix_notification_a_envoyer', $noms);

        // Cle primaire + cinq index documentes (trois simples/composites,
        // deux partiels nommes) = six relations d'index au total.
        $this->assertCount(6, $noms);
    }
}
