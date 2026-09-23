<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ARCHI-L5 § seuils_qualite.tables_de_L5_sans_filiale_id,
 * .ecritures_de_pilotage_dans_une_table_core,
 * .fk_cascadantes_vers_entites_protegees. Preuve SQL, contre PostgreSQL
 * reel, que les onze tables du modele_donnees vivent EXCLUSIVEMENT dans le
 * schema pilotage, portent toutes filiale_id NOT NULL, et qu'aucune FK ne
 * cascade vers une entite protegee (RG-P20, EF-P2.4).
 */
class SchemaPilotageTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private const ONZE_TABLES = [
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
    ];

    public function test_les_onze_tables_du_contrat_existent_exclusivement_dans_le_schema_pilotage(): void
    {
        $espacesReserves = implode(',', array_fill(0, count(self::ONZE_TABLES), '?'));

        $lignes = DB::select(
            "SELECT table_schema, table_name
             FROM information_schema.tables
             WHERE table_name IN ({$espacesReserves})",
            self::ONZE_TABLES
        );

        $parSchema = [];

        foreach ($lignes as $ligne) {
            $parSchema[$ligne->table_schema][] = $ligne->table_name;
        }

        $attendues = self::ONZE_TABLES;
        sort($attendues);

        $obtenues = $parSchema['pilotage'] ?? [];
        sort($obtenues);

        $this->assertSame(
            $attendues,
            $obtenues,
            'Les onze tables attendues ne sont pas toutes dans pilotage.'
        );

        $this->assertArrayNotHasKey('core', $parSchema, 'Une table de pilotage existe dans core.');
        $this->assertArrayNotHasKey('suivi', $parSchema, 'Une table de pilotage existe dans suivi.');

        // Exactement onze : aucune table supplementaire, aucun doublon de
        // nom entre schemas.
        $this->assertCount(11, array_merge(...array_values($parSchema)));
    }

    public function test_les_onze_tables_portent_toutes_filiale_id_not_null(): void
    {
        $violations = [];

        foreach (self::ONZE_TABLES as $table) {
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
     * seuils_qualite.fk_cascadantes_vers_entites_protegees — aucune FK ON
     * DELETE CASCADE/SET NULL vers core.piste, core.activite,
     * core.utilisateur, core.filiale, ni vers les entites de pilotage
     * nommees comme protegees.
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
                AND (
                    (ccu.table_schema = 'core' AND ccu.table_name IN ('piste', 'activite', 'utilisateur', 'filiale'))
                    OR (ccu.table_schema = 'pilotage' AND ccu.table_name IN ('ligne_offre', 'bareme_entree', 'etape_bareme', 'grille_scoring', 'critere_scoring', 'option_critere', 'evaluation'))
                )
                AND rc.delete_rule IN ('CASCADE', 'SET NULL')
        SQL);

        $violations = array_map(
            fn (object $ligne): string => "{$ligne->schema_source}.{$ligne->table_source} -> {$ligne->schema_cible}.{$ligne->table_cible} ({$ligne->delete_rule})",
            $lignes
        );

        $this->assertSame([], $violations, "FK cascadante(s) vers une entite protegee :\n".implode("\n", $violations));
    }

    /**
     * seuils_qualite.triggers_d_immuabilite_poses — exactement trois
     * familles (ADR-L5-02, ADR-L5-03), sur les six tables attendues.
     */
    public function test_les_trois_familles_de_triggers_dimmuabilite_sont_posees(): void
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
            'bareme_entree:trg_bareme_entree_immuable',
            'critere_scoring:trg_critere_scoring_immuable',
            'entree_pipeline:trg_entree_pipeline_gel',
            'etape_bareme:trg_etape_bareme_immuable',
            'grille_scoring:trg_grille_scoring_immuable',
            'option_critere:trg_option_critere_immuable',
        ];

        sort($paires);
        sort($attendues);

        $this->assertSame($attendues, $paires);
    }
}
