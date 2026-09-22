<?php

namespace Modules\Pilotage\Http\Controllers\Concerns;

use Modules\Core\Models\Devis;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Services\ValeurPiste;

/**
 * RG-P11, docs/calculs.md § 2 — « devis actif (emis/accepte, version la
 * plus haute) sinon montant_estime, sinon null quand la piste n'est pas
 * entree au pipeline ». MEME CONDITION que Pilotage\Services\ValeurPiste::
 * pourPistes() (deja livre, APPELE ici pour la VALEUR, jamais reecrit),
 * reproduite pour NOMMER LA SOURCE (le service ne rend qu'un entier, jamais
 * quelle branche a repondu) — partagee par toutes les sorties qui portent
 * source_valeur (EntreePipeline, ResultatEvaluation, DetailProbabilite,
 * LignePipeline via Pilotage\Services\VuePipeline).
 */
trait DeriveValeurPisteEtSource
{
    /**
     * @return array{0: ?int, 1: ?string}
     */
    private function valeurEtSourcePourPiste(ValeurPiste $service, int $pisteId): array
    {
        $devisActif = Devis::query()->where('piste_id', $pisteId)->whereIn('statut', ['emis', 'accepte'])->exists();

        if ($devisActif) {
            return [$service->pourPiste($pisteId), 'devis'];
        }

        $entree = EntreePipeline::query()->where('piste_id', $pisteId)->exists();

        if ($entree) {
            return [$service->pourPiste($pisteId), 'montant_estime'];
        }

        return [null, null];
    }
}
