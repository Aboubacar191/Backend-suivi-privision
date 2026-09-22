<?php

namespace Modules\Pilotage\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Modules\Core\Events\PisteQualifiee;
use Modules\Core\Services\ActivationModule;

/**
 * RG-P03 — ADR-L5-05 point (1), arbitrage MOA AMB-L5-01 (17/09/2026).
 *
 * N'INSERE RIEN : la table d'entree au pipeline porte SEPT colonnes
 * NOT NULL (ligne d'offre, bareme, etape du bareme, concurrence a l'entree,
 * probabilite de base, plafond, montant estime) qu'aucun automate ne peut
 * renseigner — seul le commercial les choisit (EF-P3.4, EF-P5.3). La file
 * d'attente d'entree est un ENSEMBLE DERIVE : pistes qualifiees SANS ligne
 * d'entree (docs/api.md ligne 117), lu par Pilotage\Services\VuePipeline
 * (mission separee) — jamais materialise par cet ecouteur.
 *
 * Se contente de verifier l'activation du module et de journaliser
 * l'ouverture du droit d'entree : PROPRIETE TESTEE EXPLICITEMENT (ADR-L5-05,
 * conventions.strategie_tests.test_des_ecouteurs point f), pas supposee.
 *
 * File 'default', connexion suivant QUEUE_CONNECTION (jamais figee en dur :
 * voir le defaut corrige de
 * Suivi\Listeners\RecalculerCouvertureApresActivite), tries = 5,
 * backoff [10, 60, 300, 900]. Un echec de cet ecouteur ne bloque JAMAIS
 * Core\Services\TransitionStatutPiste : la garantie vient de la file et de
 * Core\Services\PublicationEvenement (ADR-L2-01 couche 2), pas d'un
 * try/catch de confort — aucun n'est pose ici.
 */
class OuvrirEntreePipeline implements ShouldQueue
{
    use InteractsWithQueue;

    public string $queue = 'default';

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(private readonly ActivationModule $activationModule) {}

    public function handle(PisteQualifiee $evenement): void
    {
        if (! $this->activationModule->estActif($evenement->filialeId, 'pilotage')) {
            return;
        }

        Log::info('pilotage.pipeline.entree_eligible', [
            'piste_id' => $evenement->pisteId,
            'filiale_id' => $evenement->filialeId,
            'qualifiee_le' => $evenement->qualifieeLe,
        ]);
    }
}
