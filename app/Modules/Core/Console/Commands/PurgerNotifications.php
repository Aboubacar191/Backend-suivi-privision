<?php

namespace Modules\Core\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Modules\Core\Services\PurgeNotifications;

/**
 * ARCHI-L7 § ADR-L7-06, ecouteurs_et_taches.option_date_de_reference --
 * commande QUOTIDIENNE, planifiee dans bootstrap/app.php withSchedule().
 * NE CALCULE RIEN : elle resout la date de reference puis delegue a
 * Modules\Core\Services\PurgeNotifications (forme identique a Modules\
 * Pilotage\Console\Commands\CalculerSuiviPeriode, ADR-L6-07 -- une commande
 * selectionne/delegue, elle ne calcule pas).
 *
 * --date=AAAA-MM-JJ, par defaut le jour courant : CHAQUE commande
 * planifiee de L7 l'accepte (pas un confort de developpeur -- le seul
 * moyen de rattraper un jour ou le scheduler n'a pas tourne, ET-04 ne
 * visant que 99,5 % en heures ouvrees).
 */
class PurgerNotifications extends Command
{
    protected $signature = 'core:purger-notifications {--date= : Date de reference AAAA-MM-JJ (defaut : aujourd\'hui)}';

    protected $description = "Supprime physiquement les notifications de plus de 180 jours dont l'envoi n'est plus en attente (ADR-L7-06, ET-08).";

    public function __construct(private readonly PurgeNotifications $purge)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $dateOption = $this->option('date');

        $reference = $dateOption !== null
            ? Carbon::parse($dateOption)
            : Carbon::now();

        $supprimees = $this->purge->purger($reference);

        $this->info("core:purger-notifications : {$supprimees} notification(s) purgee(s).");

        return self::SUCCESS;
    }
}
