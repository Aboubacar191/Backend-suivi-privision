<?php

namespace Modules\Pilotage\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Core\Events\DevisAccepte;
use Modules\Core\Services\ActivationModule;
use Modules\Pilotage\Services\HistoriqueProbabilite;
use Modules\Pilotage\Services\ValeurPiste;

/**
 * RG-P15 — ADR-L5-05 point (4).
 *
 * date = accepteLe TRANSPORTE par l'evenement (core.devis.date_acceptation,
 * la date SAISIE) — JAMAIS now() : un rejeu de file (tries = 5) ne doit
 * JAMAIS deplacer le mois d'imputation du CA signe (RG-P15). probabilite
 * FIGEE a 1.0000 (piste gagnee, RG-P09) ; ca_pondere = valeur_piste, une
 * piste a 100 % pondere sa pleine valeur.
 *
 * File 'default', connexion suivant QUEUE_CONNECTION (jamais figee en dur),
 * tries = 5, backoff [10, 60, 300, 900]. Un echec ne bloque JAMAIS
 * Core\Services\ReponseDevis : garanti par la file et
 * Core\Services\PublicationEvenement, pas par un try/catch de confort.
 */
class EnregistrerCaSigne implements ShouldQueue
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

    public function handle(DevisAccepte $evenement): void
    {
        if (! $this->activationModule->estActif($evenement->filialeId, 'pilotage')) {
            return;
        }

        $valeur = $this->valeurPiste->pourPiste($evenement->pisteId);

        $this->historique->enregistrer(
            filialeId: $evenement->filialeId,
            pisteId: $evenement->pisteId,
            date: $evenement->accepteLe,
            probabilite: '1.0000',
            score: null,
            valeurPiste: $valeur,
            caPondere: $valeur,
            declencheur: 'devis_accepte',
            auteurId: $evenement->declencheurUtilisateurId,
        );
    }
}
