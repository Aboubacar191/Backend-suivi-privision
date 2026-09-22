<?php

namespace Modules\Pilotage\Services;

use Illuminate\Support\Collection;
use Modules\Core\Models\Piste;

/**
 * EF-P5.4, EF-P5.5, ADR-L5-08 — compose la vue pipeline (lignes + totaux)
 * en un nombre CONSTANT de requetes, quel que soit le nombre de pistes :
 * appelle les formes GROUPEES anti N+1 de CalculProbabilite et ValeurPiste
 * (pourPistes(), jamais pourPiste() en boucle — c'est le N+1 le plus
 * previsible du lot, ADR-L5-08). N'EMET AUCUNE REQUETE ELLE-MEME.
 *
 * LA PROBABILITE COURANTE N'EST NI STOCKEE NI TRIEE ICI (ADR-L5-08) : le
 * tri et le filtre sur la probabilite ajustee ou sur le CA pondere ne sont
 * PAS supportes en L5 — ce service compose sur l'ENSEMBLE deja filtre et
 * pagine par l'appelant (Controller, hors perimetre de cette mission).
 */
final class VuePipeline
{
    public function __construct(
        private readonly CalculProbabilite $calculProbabilite,
        private readonly ValeurPiste $valeurPiste,
    ) {}

    /**
     * @param  Collection<int, Piste>  $pistes
     * @return array{lignes: list<array{piste_id: int, probabilite: string|null, valeur_piste: int, ca_pondere: int}>, totaux: array{pipeline_brut: int, pipeline_pondere: int}}
     */
    public function composer(Collection $pistes): array
    {
        $pisteIds = $pistes->pluck('id')->all();

        $probabilites = $this->calculProbabilite->pourPistes($pisteIds);
        $valeurs = $this->valeurPiste->pourPistes($pisteIds);

        $lignes = [];
        $pipelineBrut = 0;
        $pipelinePondere = 0;

        foreach ($pistes as $piste) {
            $probabilite = $probabilites[$piste->getKey()] ?? null;
            $valeur = $valeurs[$piste->getKey()] ?? 0;
            $caPondere = $probabilite === null ? 0 : HistoriqueProbabilite::caPondere($valeur, $probabilite);

            $lignes[] = [
                'piste_id' => $piste->getKey(),
                'probabilite' => $probabilite,
                'valeur_piste' => $valeur,
                'ca_pondere' => $caPondere,
            ];

            $pipelineBrut += $valeur;
            $pipelinePondere += $caPondere;
        }

        return [
            'lignes' => $lignes,
            'totaux' => [
                'pipeline_brut' => $pipelineBrut,
                'pipeline_pondere' => $pipelinePondere,
            ],
        ];
    }
}
