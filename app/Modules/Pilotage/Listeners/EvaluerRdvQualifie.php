<?php

namespace Modules\Pilotage\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Modules\Core\Events\ActiviteEnregistree;
use Modules\Core\Models\Activite;
use Modules\Core\Services\ActivationModule;
use Modules\Pilotage\Services\DetecteurRdvQualifie;

/**
 * RG-P12 — ADR-L5-05 point (2).
 *
 * NE PERSISTE RIEN : la proposition d'evaluation d'EF-P4.5 est une
 * information EXPOSEE PAR L'API, calculee A LA LECTURE — jamais un
 * enregistrement. EF-P4.5 precise qu'elle ne doit JAMAIS bloquer la saisie
 * de l'activite, ce que la file garantit deja.
 *
 * Ne fait rien si pisteId est null (prospection amont sans piste, ARCHI-L2) :
 * aucun RDV n'est qualifiable sans piste.
 *
 * Delegue a Pilotage\Services\DetecteurRdvQualifie (fonction pure) : appele,
 * jamais reecrit.
 */
class EvaluerRdvQualifie implements ShouldQueue
{
    use InteractsWithQueue;

    public string $queue = 'default';

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(
        private readonly ActivationModule $activationModule,
        private readonly DetecteurRdvQualifie $detecteur,
    ) {}

    public function handle(ActiviteEnregistree $evenement): void
    {
        if (! $this->activationModule->estActif($evenement->filialeId, 'pilotage')) {
            return;
        }

        if ($evenement->pisteId === null) {
            return;
        }

        $activite = Activite::query()->with('typeActivite')->find($evenement->activiteId);

        if ($activite === null) {
            return;
        }

        Log::info('pilotage.rdv.evalue', [
            'activite_id' => $evenement->activiteId,
            'piste_id' => $evenement->pisteId,
            'rdv_qualifie' => $this->detecteur->estRdvQualifie($activite),
        ]);
    }
}
