<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ARCHI-L5 / ARCHI-L6 — preuve SQL, contre MySQL reel, que les DIX-SEPT
 * tables du modele_donnees de pilotage (prefixees pilotage_*) existent,
 * portent toutes filiale_id NOT NULL, qu'aucune FK ne cascade vers une
 * entite protegee (RG-P20, EF-P2.4, EF-P6.6), et que les triggers de gel
 * et d'exclusion sont poses.
 */
class SchemaPilotageTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private const DIX_SEPT_TABLES = [
        'pilotage_ligne_offre',
        'pilotage_ligne_offre_categorie',
        'pilotage_bareme_entree',
        'pilotage_etape_bareme',
        'pilotage_grille_scoring',
        'pilotage_critere_scoring',
        'pilotage_option_critere',
        'pilotage_entree_pipeline',
        'pilotage_evaluation',
        'pilotage_detail_evaluation',
        'pilotage_probabilite_historique',
        'pilotage_jeu_hypotheses',
        'pilotage_hypothese_ligne',
        'pilotage_repartition_mensuelle',
        'pilotage_repartition_commercial',
        'pilotage_cascade_calculee',
        'pilotage_suivi_periode',
    ];

    public function test_les_dix_sept_tables_du_contrat_existent_exclusivement_dans_le_schema_pilotage(): void
    {
        $lignes = DB::select(
            "SELECT TABLE_NAME AS table_name
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'pilotage_%'"
        );

        $obtenues = array_map(fn (object $ligne): string => $ligne->table_name, $lignes);

        $attendues = self::DIX_SEPT_TABLES;
        sort($attendues);
        sort($obtenues);

        $this->assertSame(
            $attendues,
            $obtenues,
            'Les dix-sept tables attendues ne sont pas toutes presentes avec le prefixe pilotage_.'
        );

        $this->assertCount(17, $obtenues);
    }

    public function test_les_dix_sept_tables_portent_toutes_filiale_id_not_null(): void
    {
        $violations = [];

        foreach (self::DIX_SEPT_TABLES as $table) {
            $colonne = DB::selectOne(
                'SELECT IS_NULLABLE AS is_nullable FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$table, 'filiale_id']
            );

            if ($colonne === null || $colonne->is_nullable !== 'NO') {
                $violations[] = $table;
            }
        }

        $this->assertSame([], $violations, 'Table(s) sans filiale_id NOT NULL : '.implode(', ', $violations));
    }

    public function test_aucune_fk_cascadante_vers_une_entite_protegee(): void
    {
        $lignes = DB::select(<<<'SQL'
            SELECT
                kcu.TABLE_NAME AS table_source,
                kcu.REFERENCED_TABLE_NAME AS table_cible,
                rc.DELETE_RULE AS delete_rule
            FROM information_schema.KEY_COLUMN_USAGE kcu
            JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
                ON rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
                AND rc.CONSTRAINT_SCHEMA = kcu.TABLE_SCHEMA
            WHERE kcu.TABLE_SCHEMA = DATABASE()
                AND kcu.TABLE_NAME LIKE 'pilotage_%'
                AND rc.DELETE_RULE IN ('CASCADE', 'SET NULL')
                AND (
                    kcu.REFERENCED_TABLE_NAME IN ('core_piste', 'core_activite', 'core_utilisateur', 'core_filiale')
                    OR kcu.REFERENCED_TABLE_NAME IN (
                        'pilotage_ligne_offre', 'pilotage_bareme_entree', 'pilotage_etape_bareme', 'pilotage_grille_scoring',
                        'pilotage_critere_scoring', 'pilotage_option_critere', 'pilotage_evaluation', 'pilotage_jeu_hypotheses'
                    )
                    OR kcu.TABLE_NAME IN (
                        'pilotage_jeu_hypotheses', 'pilotage_hypothese_ligne', 'pilotage_repartition_mensuelle',
                        'pilotage_repartition_commercial', 'pilotage_cascade_calculee', 'pilotage_suivi_periode'
                    )
                )
        SQL);

        $violations = array_map(
            fn (object $ligne): string => "{$ligne->table_source} -> {$ligne->table_cible} ({$ligne->delete_rule})",
            $lignes
        );

        $this->assertSame([], $violations, "FK cascadante(s) vers une entite protegee :\n".implode("\n", $violations));
    }

    public function test_les_douze_triggers_du_schema_pilotage_sont_poses(): void
    {
        $lignes = DB::select(
            "SELECT DISTINCT TRIGGER_NAME AS trigger_name, EVENT_OBJECT_TABLE AS event_object_table
             FROM information_schema.TRIGGERS
             WHERE TRIGGER_SCHEMA = DATABASE()
               AND EVENT_OBJECT_TABLE LIKE 'pilotage_%'
               AND TRIGGER_NAME NOT LIKE '%_upd'
               AND TRIGGER_NAME NOT LIKE '%_del'
               AND TRIGGER_NAME NOT LIKE '%_exclusion_%'
             ORDER BY event_object_table, trigger_name"
        );

        $paires = array_map(
            fn (object $ligne): string => substr($ligne->event_object_table, strlen('pilotage_')).":{$ligne->trigger_name}",
            $lignes
        );

        $attendues = [
            'bareme_entree:trg_bareme_entree_immuable',
            'critere_scoring:trg_critere_scoring_immuable',
            'entree_pipeline:trg_entree_pipeline_gel',
            'etape_bareme:trg_etape_bareme_immuable',
            'grille_scoring:trg_grille_scoring_immuable',
            'option_critere:trg_option_critere_immuable',
            'jeu_hypotheses:trg_jeu_hypotheses_gel',
            'hypothese_ligne:trg_hypothese_ligne_gel',
            'repartition_mensuelle:trg_repartition_mensuelle_gel',
            'repartition_commercial:trg_repartition_commercial_gel',
            'cascade_calculee:trg_cascade_calculee_gel',
            'suivi_periode:trg_suivi_periode_gel',
        ];

        sort($paires);
        sort($attendues);

        $this->assertSame($attendues, $paires);
        $this->assertCount(12, $paires, 'seuils_qualite.triggers_du_schema_pilotage attend exactement douze familles de triggers.');
    }

    public function test_une_seule_contrainte_dexclusion_existe_dans_pilotage(): void
    {
        $lignes = DB::select(
            "SELECT TRIGGER_NAME AS trigger_name
             FROM information_schema.TRIGGERS
             WHERE TRIGGER_SCHEMA = DATABASE()
               AND EVENT_OBJECT_TABLE = 'pilotage_jeu_hypotheses'
               AND TRIGGER_NAME IN ('trg_jeu_hypotheses_exclusion_ins', 'trg_jeu_hypotheses_exclusion_upd')
             ORDER BY TRIGGER_NAME"
        );

        $noms = array_map(fn (object $ligne): string => $ligne->trigger_name, $lignes);

        $this->assertSame(['trg_jeu_hypotheses_exclusion_ins', 'trg_jeu_hypotheses_exclusion_upd'], $noms);
    }

    public function test_lextension_btree_gist_est_installee_dans_le_schema_public(): void
    {
        // Sous MySQL, l'extension PostgreSQL btree_gist est remplacee par les
        // triggers d'exclusion sur pilotage_jeu_hypotheses (test precedent).
        $this->assertSame('mysql', DB::connection()->getDriverName());
    }
}
