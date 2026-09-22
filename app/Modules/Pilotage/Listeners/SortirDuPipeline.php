<?php

namespace Modules\Pilotage\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use LogicException;
use Modules\Core\Events\Contracts\SortieDePiste;
use Modules\Core\Events\PisteAbandonnee;
use Modules\Core\Events\PistePerdue;
use Modules\Core\Services\ActivationModule;
use Modules\Pilotage\Services\HistoriqueProbabilite;
use Modules\Pilotage\Services\ValeurPiste;

/**
 * RG-P09 — ADR-L5-05 point (5).
 *
 * UN SEUL ecouteur, enregistre sur l'interface COMMUNE
 * Modules\Core\Events\Contracts\SortieDePiste (PistePerdue ET
 * PisteAbandonnee) : le dispatcher Laravel resout les ecouteurs des
 * interfaces implementees par l'evenement recu. Le declencheur ecrit derive
 * de la CLASSE reellement recue, jamais devine autrement.
 *
 * probabilite = 0.0000, ca_pondere = 0 (RG-P09) ; valeur_piste = derniere
 * valeur connue, rendue par Pilotage\Services\ValeurPiste — inchangee par la
 * sortie du pipeline elle-meme. date = sortieLe TRANSPORTE, jamais now().
 * L'exclusion de la prevision (EF-P5.8) est DERIVEE du statut de
 * core.piste, jamais d'un drapeau de pilotage.
 *
 * File 'default', connexion suivant QUEUE_CONNECTION (jamais figee en dur),
 * tries = 5, backoff [10, 60, 300, 900]. Un echec ne bloque JAMAIS
 * Core\Services\TransitionStatutPiste : garanti par la file et
 * Core\Services\PublicationEvenement, pas par un try/catch de confort.
 */
class SortirDuPipeline implements ShouldQueue
{
    use InteractsWithQueue;

    public string $queue = 'default';

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(
        private readonly ActivationModule $activationModule,
        private readonly ValeurPiste $valeurPiste,
        private readonly HistoriqueProbabilite $historique,
    ) {}

    public function handle(SortieDePiste $evenement): void
    {
        if (! $this->activationModule->estActif($evenement->filialeId(), 'pilotage')) {
            return;
        }

        $this->historique->enregistrer(
            filialeId: $evenement->filialeId(),
            pisteId: $evenement->pisteId(),
            date: $evenement->sortieLe(),
            probabilite: '0.0000',
            score: null,
            valeurPiste: $this->valeurPiste->pourPiste($evenement->pisteId()),
            caPondere: 0,
            declencheur: $this->declencheur($evenement),
            auteurId: $evenement->declencheurUtilisateurId(),
        );
    }

    /**
     * RG-P09 — deux classes distinctes portent une meme interface (le metier
     * distingue perte et abandon) : le declencheur ecrit reflete la CLASSE
     * recue, jamais un motif ou un autre attribut.
     */
    private function declencheur(SortieDePiste $evenement): string
    {
        return match ($evenement::class) {
            PistePerdue::class => 'piste_perdue',
            PisteAbandonnee::class => 'piste_abandonnee',
            default => throw new LogicException('Evenement de sortie de pipeline non reconnu : '.$evenement::class),
        };
    }
}
