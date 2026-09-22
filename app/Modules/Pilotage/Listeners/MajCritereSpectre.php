<?php

namespace Modules\Pilotage\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Modules\Core\Events\SpectreMisAJour;
use Modules\Core\Services\ActivationModule;

/**
 * RG-P06 — ADR-L5-05 point (6), ADR-L5-06.
 *
 * NE PERSISTE RIEN : le PREREMPLISSAGE du critere « acces au spectre de
 * decision » est calcule EN PULL, a la demande d'un formulaire d'evaluation,
 * par Pilotage\Services\PreremplissageCritere (mission separee), qui
 * injecte l'INTERFACE Core\Contracts\FournisseurCouvertureDecisionnelle —
 * jamais une implementation de suivi. Conserver la valeur recue ici la
 * dupliquerait hors de suivi et la rendrait perimee des le premier
 * evenement perdu (ADR-L5-06, option PUSH ecartee).
 *
 * Reste ECRIT et ENREGISTRE : il est le point d'accroche de l'alerte L6
 * « la couverture a change depuis la derniere evaluation ». Une suppression
 * « de code mort » en revue serait une regression (dette_assumee).
 *
 * File 'default', connexion suivant QUEUE_CONNECTION (jamais figee en dur),
 * tries = 5, backoff [10, 60, 300, 900]. Un echec ne bloque JAMAIS
 * l'emetteur (suivi) : garanti par la file et
 * Core\Services\PublicationEvenement, pas par un try/catch de confort.
 */
class MajCritereSpectre implements ShouldQueue
{
    use InteractsWithQueue;

    public string $queue = 'default';

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(private readonly ActivationModule $activationModule) {}

    public function handle(SpectreMisAJour $evenement): void
    {
        if (! $this->activationModule->estActif($evenement->filialeId, 'pilotage')) {
            return;
        }

        Log::info('pilotage.spectre.mis_a_jour_recu', [
            'piste_id' => $evenement->pisteId,
            'filiale_id' => $evenement->filialeId,
            'couverture' => $evenement->couverture,
        ]);
    }
}
