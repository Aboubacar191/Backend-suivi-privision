<?php

namespace Modules\Suivi\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Core\Events\ActiviteEnregistree;
use Modules\Suivi\Services\PublicationCouverture;

/**
 * ARCHI-L3 § ADR-L3-01 — DEUXIEME declencheur de l'evenement de couverture
 * declare dans Modules\Core\Events (seul Suivi\Services\PublicationCouverture
 * l'emet) : le NUMERATEUR de RG-09 change quand une activite est enregistree, cote core,
 * sans que suivi soit appele par personne. Sans cet ecouteur, la couverture
 * vue par pilotage se fige des que le spectre cesse d'etre edite.
 *
 * File 'default', connexion redis, tries=5, backoff [10,60,300,900] — repris
 * a l'identique de la couche 1 d'ADR-L2-01. La CONNEXION N'EST PAS FIGEE en
 * dur sur cette classe (pas de propriete $connection) : elle suit
 * QUEUE_CONNECTION, 'redis' en production (config/queue.php, .env), 'sync'
 * en test (phpunit.xml) — pinner 'redis' ici rendrait ce listener
 * injoignable par la suite de tests (aucun worker Redis n'y tourne) sans
 * rien y gagner en production, ou 'redis' est deja le defaut. Un echec de
 * cet ecouteur NE BLOQUE JAMAIS Core\Services\EnregistrementActivite : c'est
 * la contrepartie du traitement en file.
 */
class RecalculerCouvertureApresActivite implements ShouldQueue
{
    use InteractsWithQueue;

    public string $queue = 'default';

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(private readonly PublicationCouverture $publicationCouverture) {}

    /**
     * pisteId NULLABLE (ActiviteEnregistree, ADR-L2-01) : une activite
     * rattachee au seul tiers ne change aucune couverture de piste, on
     * ressort sans rien faire.
     */
    public function handle(ActiviteEnregistree $evenement): void
    {
        if ($evenement->pisteId === null) {
            return;
        }

        $this->publicationCouverture->publierPour($evenement->pisteId, $evenement->filialeId, $evenement->declencheurUtilisateurId);
    }
}
