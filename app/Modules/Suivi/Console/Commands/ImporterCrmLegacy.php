<?php

declare(strict_types=1);

namespace Modules\Suivi\Console\Commands;

use Illuminate\Console\Command;
use Modules\Suivi\Services\ImportateurCrmLegacy;
use Throwable;

/**
 * Commande Artisan d'importation ETL de la base de données legacy crm-ld-holding.
 *
 * Décision LLM Council Bonus Peer-Review (16/11/2026).
 */
class ImporterCrmLegacy extends Command
{
    protected $signature = 'suivi:importer-crm-legacy
                            {--host=127.0.0.1 : Hôte MySQL de la base legacy}
                            {--port=3306 : Port MySQL}
                            {--database=enica473000_20ynajt : Nom de la base legacy}
                            {--username=root : Utilisateur MySQL}
                            {--password= : Mot de passe MySQL}
                            {--connection= : Nom d\'une connexion existante définie dans database.php}
                            {--dry-run : Exécute la simulation sans persister les modifications en base}';

    protected $description = 'Importe et convertit les données du CRM legacy crm-ld-holding vers le schéma MySQL 8.4 de Backend-suivi-privision.';

    public function __construct(private readonly ImportateurCrmLegacy $importateur)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->info('========================================================================');
        $this->info('  ETL Legacy Migration : crm-ld-holding -> Backend-suivi-privision      ');
        $this->info('========================================================================');

        $dryRun = (bool) $this->option('dry-run');
        if ($dryRun) {
            $this->warn('MODE SIMULATION ACTIF (--dry-run) : aucun changement ne sera persisté en base.');
        }

        $config = [
            'host' => (string) $this->option('host'),
            'port' => (int) $this->option('port'),
            'database' => (string) $this->option('database'),
            'username' => (string) $this->option('username'),
            'password' => (string) ($this->option('password') ?? ''),
            'connection' => $this->option('connection') ? (string) $this->option('connection') : null,
        ];

        $source = $config['connection'] ?? "{$config['username']}@{$config['host']}:{$config['port']}/{$config['database']}";
        $this->line("Source : <fg=cyan>{$source}</>");

        try {
            $resultat = $this->importateur->importer(
                $config,
                $dryRun,
                function (string $etape, int $avancement, int $total): void {
                    $this->line(sprintf('  [Étape %d/%d] %s...', $avancement, $total, $etape));
                }
            );

            $this->newLine();
            $this->info('Migration terminée avec succès !');

            $stats = $resultat['statistiques'];
            $rows = [
                ['Groupes (core_groupe)', $stats['groupes']],
                ['Filiales (core_filiale)', $stats['filiales']],
                ['Utilisateurs (core_utilisateur)', $stats['utilisateurs']],
                ['Tiers (core_tiers)', $stats['tiers']],
                ['Qualifications Tiers (suivi_qualification_tiers)', $stats['qualifications_tiers']],
                ['Affectations Portefeuille (suivi_affectation_compte)', $stats['affectations_comptes']],
                ['Contacts (core_contact)', $stats['contacts']],
                ['Solutions existantes (suivi_solution_existante)', $stats['solutions_existantes']],
                ['Pistes d\'affaires (core_piste)', $stats['pistes']],
                ['Documents de piste (suivi_document_piste)', $stats['documents_piste']],
                ['Spectres décisionnels (suivi_spectre_piste)', $stats['spectres']],
                ['Activités réalisées (core_activite - RG-10)', $stats['activites_realisees']],
                ['Actions de suivi (suivi_action_suivi - RG-10)', $stats['actions_suivi']],
                ['Devis commerciaux (core_devis - RG-33)', $stats['devis']],
                ['Lignes de devis (suivi_ligne_devis)', $stats['lignes_devis']],
            ];

            $this->table(['Entité cible', 'Enregistrements migrés'], $rows);

            if (! empty($resultat['avertissements'])) {
                $this->warn('Avertissements relevés :');
                foreach ($resultat['avertissements'] as $avertissement) {
                    $this->line("  - {$avertissement}");
                }
            }

            if ($dryRun) {
                $this->warn('SIMULATION TERMINÉE : Rollback effectué, la base de données reste inchangée.');
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->newLine();
            $this->error("Erreur critique durant la migration : {$e->getMessage()}");
            $this->line($e->getTraceAsString());

            return self::FAILURE;
        }
    }
}
