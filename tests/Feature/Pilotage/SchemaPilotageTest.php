<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ARCHI-L5 § seuils_qualite.tables_de_L5_sans_filiale_id,
 * .ecritures_de_pilotage_dans_une_table_core,
 * .fk_cascadantes_vers_entites_protegees ; ARCHI-L6 §
 * seuils_qualite.tables_de_L6_sans_filiale_id, .triggers_du_schema_pilotage,
 * .contraintes_exclusion_dans_pilotage, .extension_btree_gist_dans_public,
 * .fk_cascadantes_vers_entites_protegees (etendue). Preuve SQL, contre
 * PostgreSQL reel, que les DIX-SEPT tables du modele_donnees (onze de L5,
 * SIX de L6) vivent EXCLUSIVEMENT dans le schema pilotage, portent toutes
 * filiale_id NOT NULL, et qu'aucune FK ne cascade vers une entite protegee
 * (RG-P20, EF-P2.4, EF-P6.6).
 *
 * TRIE LES DEUX COTES AVANT DE COMPARER (lecon consignee dans la mission :
 * une comparaison d'ordre non garanti a rendu ce test intermittent une
 * fois).
 */
class SchemaPilotageTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private const DIX_SEPT_TABLES = [
        // Onze tables de L5.
        'ligne_offre',
        'ligne_offre_categorie',
        'bareme_entree',
        'etape_bareme',
        'grille_scoring',
        'critere_scoring',
        'option_critere',
        'entree_pipeline',
        'evaluation',
        'detail_evaluation',
        'probabilite_historique',
        // Six tables de L6 (ARCHI-L6 § modele_donnees).
        'jeu_hypotheses',
        'hypothese_ligne',
        'repartition_mensuelle',
        'repartition_commercial',
        'cascade_calculee',
        'suivi_periode',
    ];

    public function test_les_dix_sept_tables_du_contrat_existent_exclusivement_dans_le_schema_pilotage(): void
    {
        $espacesReserves = implode(',', array_fill(0, count(self::DIX_SEPT_TABLES), '?'));

        $lignes = DB::select(
            "SELECT table_schema, table_name
             FROM information_schema.tables
             WHERE table_name IN ({$espacesReserves})",
            self::DIX_SEPT_TABLES
        );

        $parSchema = [];

        foreach ($lignes as $ligne) {
            $parSchema[$ligne->table_schema][] = $ligne->table_name;
        }

        $attendues = self::DIX_SEPT_TABLES;
        sort($attendues);

        $obtenues = $parSchema['pilotage'] ?? [];
        sort($obtenues);

        $this->assertSame(
            $attendues,
            $obtenues,
            'Les dix-sept tables attendues ne sont pas toutes dans pilotage.'
        );

        $this->assertArrayNotHasKey('core', $parSchema, 'Une table de pilotage existe dans core.');
        $this->assertArrayNotHasKey('suivi', $parSchema, 'Une table de pilotage existe dans suivi.');

        // Exactement dix-sept : aucune table supplementaire, aucun doublon
        // de nom entre schemas.
        $this->assertCount(17, array_merge(...array_values($parSchema)));
    }

    public function test_les_dix_sept_tables_portent_toutes_filiale_id_not_null(): void
    {
        $violations = [];

        foreach (self::DIX_SEPT_TABLES as $table) {
            $colonne = DB::selectOne(
                'SELECT is_nullable FROM information_schema.columns
                 WHERE table_schema = ? AND table_name = ? AND column_name = ?',
                ['pilotage', $table, 'filiale_id']
            );

            if ($colonne === null || $colonne->is_nullable !== 'NO') {
                $violations[] = $table;
            }
        }

        $this->assertSame([], $violations, 'Table(s) sans filiale_id NOT NULL : '.implode(', ', $violations));
    }

    /**
     * seuils_qualite.fk_cascadantes_vers_entites_protegees — ETENDUE PAR
     * ARCHI-L6 aux six tables de L6, tant en source ('depuis') qu'en cible
     * ('vers') : aucune FK ON DELETE CASCADE/SET NULL vers core.piste,
     * core.activite, core.utilisateur, core.filiale, ni vers les entites de
     * pilotage nommees comme protegees — dont, desormais,
     * pilotage.jeu_hypotheses.
     */
    public function test_aucune_fk_cascadante_vers_une_entite_protegee(): void
    {
        $lignes = DB::select(<<<'SQL'
            SELECT
                tc.table_schema AS schema_source,
                tc.table_name AS table_source,
                ccu.table_schema AS schema_cible,
                ccu.table_name AS table_cible,
                rc.delete_rule
            FROM information_schema.table_constraints tc
            JOIN information_schema.referential_constraints rc
                ON rc.constraint_name = tc.constraint_name
                AND rc.constraint_schema = tc.table_schema
            JOIN information_schema.constraint_column_usage ccu
                ON ccu.constraint_name = tc.constraint_name
                AND ccu.constraint_schema = tc.table_schema
            WHERE tc.constraint_type = 'FOREIGN KEY'
                AND tc.table_schema = 'pilotage'
                AND rc.delete_rule IN ('CASCADE', 'SET NULL')
                AND (
                    (ccu.table_schema = 'core' AND ccu.table_name IN ('piste', 'activite', 'utilisateur', 'filiale'))
                    OR (ccu.table_schema = 'pilotage' AND ccu.table_name IN (
                        'ligne_offre', 'bareme_entree', 'etape_bareme', 'grille_scoring',
                        'critere_scoring', 'option_critere', 'evaluation', 'jeu_hypotheses'
                    ))
                    OR tc.table_name IN (
                        'jeu_hypotheses', 'hypothese_ligne', 'repartition_mensuelle',
                        'repartition_commercial', 'cascade_calculee', 'suivi_periode'
                    )
                )
        SQL);

        $violations = array_map(
            fn (object $ligne): string => "{$ligne->schema_source}.{$ligne->table_source} -> {$ligne->schema_cible}.{$ligne->table_cible} ({$ligne->delete_rule})",
            $lignes
        );

        $this->assertSame([], $violations, "FK cascadante(s) vers une entite protegee :\n".implode("\n", $violations));
    }

    /**
     * seuils_qualite.triggers_du_schema_pilotage = 12 — SEPT familles :
     * les TROIS de L5 (ADR-L5-02, ADR-L5-03) plus les QUATRE de L6
     * (ADR-L6-05).
     */
    public function test_les_douze_triggers_du_schema_pilotage_sont_poses(): void
    {
        $lignes = DB::select(
            "SELECT DISTINCT trigger_name, event_object_table
             FROM information_schema.triggers
             WHERE trigger_schema = 'pilotage'
             ORDER BY event_object_table, trigger_name"
        );

        $paires = array_map(
            fn (object $ligne): string => "{$ligne->event_object_table}:{$ligne->trigger_name}",
            $lignes
        );

        $attendues = [
            // L5 — trois familles.
            'bareme_entree:trg_bareme_entree_immuable',
            'critere_scoring:trg_critere_scoring_immuable',
            'entree_pipeline:trg_entree_pipeline_gel',
            'etape_bareme:trg_etape_bareme_immuable',
            'grille_scoring:trg_grille_scoring_immuable',
            'option_critere:trg_option_critere_immuable',
            // L6 — quatre familles (ADR-L6-05).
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
        $this->assertCount(12, $paires, 'seuils_qualite.triggers_du_schema_pilotage attend exactement douze triggers.');
    }

    /**
     * seuils_qualite.contraintes_exclusion_dans_pilotage = 1 — EXACTEMENT
     * une, ex_jeu_hypotheses_periode_active (RG-P14, ADR-L6-02). Le
     * comportement de la contrainte (refus d'un chevauchement d'actifs,
     * acceptation d'un chevauchement de brouillons, etc.) est prouve par
     * tests/Feature/Pilotage/ContrainteExclusionJeuHypothesesTest.php.
     */
    public function test_une_seule_contrainte_dexclusion_existe_dans_pilotage(): void
    {
        $lignes = DB::select(
            "SELECT c.conname
             FROM pg_constraint c
             JOIN pg_namespace n ON n.oid = c.connamespace
             WHERE n.nspname = 'pilotage' AND c.contype = 'x'"
        );

        $noms = array_map(fn (object $ligne): string => $ligne->conname, $lignes);

        $this->assertSame(['ex_jeu_hypotheses_periode_active'], $noms);
    }

    /**
     * seuils_qualite.extension_btree_gist_dans_public = 1 — ADR-L6-02 :
     * l'extension doit vivre dans public, JAMAIS dans core ni pilotage
     * (le down() de la premiere migration de core fait DROP SCHEMA core
     * CASCADE et l'emporterait).
     */
    public function test_lextension_btree_gist_est_installee_dans_le_schema_public(): void
    {
        $ligne = DB::selectOne(
            "SELECT e.extname, n.nspname
             FROM pg_extension e
             JOIN pg_namespace n ON n.oid = e.extnamespace
             WHERE e.extname = 'btree_gist'"
        );

        $this->assertNotNull($ligne, 'btree_gist devrait etre installee.');
        $this->assertSame('public', $ligne->nspname, 'btree_gist doit vivre dans le schema public (ADR-L6-02).');
    }
}
