<?php

namespace Modules\Pilotage\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Core\Events\DevisEmis;
use Modules\Core\Services\ActivationModule;
use Modules\Pilotage\Models\Evaluation;
use Modules\Pilotage\Services\CalculProbabilite;
use Modules\Pilotage\Services\HistoriqueProbabilite;
use Modules\Pilotage\Services\ValeurPiste;

/**
 * RG-P11 — ADR-L5-05 point (3).
 *
 * N'ECRASE JAMAIS entree_pipeline.montant_estime : la valeur de piste est
 * une DERIVEE lue a la demande par Pilotage\Services\ValeurPiste (qui
 * bascule d'elle-meme sur le devis actif, RG-P11), jamais une colonne
 * recopiee. Ecrit UNE ligne d'historique, declencheur 'devis_emis',
 * date = emisLe TRANSPORTE par l'evenement — jamais now().
 *
 * SORTIE SILENCIEUSE si Pilotage\Services\CalculProbabilite ne rend aucune
 * probabilite (piste sans entree au pipeline) : cet ecouteur SUPPOSE une
 * entree pour produire une ligne exploitable, et aucune ligne n'est ecrite
 * sans valeur (ADR-L5-05).
 *
 * File 'default', connexion suivant QUEUE_CONNECTION (jamais figee en dur),
 * tries = 5, backoff [10, 60, 300, 900]. Un echec ne bloque JAMAIS
 * Core\Services\EmissionDevis : garanti par la file et
 * Core\Services\PublicationEvenement, pas par un try/catch de confort.
 */
class MajValeurPiste implements ShouldQueue
{
    use InteractsWithQueue;

    public string $queue = 'default';

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(
        private readonly ActivationModule $activationModule,
        private readonly CalculProbabilite $calculProbabilite,
        private readonly ValeurPiste $valeurPiste,
        private readonly HistoriqueProbabilite $historique,
    ) {}

    public function handle(DevisEmis $evenement): void
    {
        if (! $this->activationModule->estActif($evenement->filialeId, 'pilotage')) {
            return;
        }

        $probabilite = $this->calculProbabilite->pourPiste($evenement->pisteId);

        if ($probabilite === null) {
            return;
        }

        $valeur = $this->valeurPiste->pourPiste($evenement->pisteId);

        $this->historique->enregistrer(
            filialeId: $evenement->filialeId,
            pisteId: $evenement->pisteId,
            date: $evenement->emisLe,
            probabilite: $probabilite,
            score: $this->dernierScore($evenement->pisteId),
            valeurPiste: $valeur,
            caPondere: HistoriqueProbabilite::caPondere($valeur, $probabilite),
            declencheur: 'devis_emis',
            auteurId: $evenement->declencheurUtilisateurId,
        );
    }

    /**
     * RG-P08 — score de la DERNIERE evaluation de la piste, ou null en son
     * absence (meme critere d'ordre que CalculProbabilite::pourPistes).
     */
    private function dernierScore(int $pisteId): ?int
    {
        return Evaluation::query()
            ->where('piste_id', $pisteId)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->value('score');
    }
}
