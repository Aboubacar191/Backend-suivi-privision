<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L5 components.schemas.TotauxPipeline (EF-P5.4). $resource ATTENDU :
 * array{pipeline_brut: int, pipeline_pondere: int, nb_pistes: int,
 * delai_score_perime_jours: int, couverture: null}. 'couverture' vaut
 * TOUJOURS null en L5 (AMB-L5-08) : l'objectif de periode qui la rendrait
 * calculable appartient au lot L6.
 *
 * 'delai_score_perime_jours' — capture 26 « Revue de pipeline » (ecran s26) :
 * la donnee existait deja (core_parametre_filiale, deja lue par
 * DetermineScorePerime pour CHAQUE ligne, RG-P07) mais n'etait rendue que
 * dans DetailProbabilite, imbriquee sous une piste precise. L'ecran de revue
 * n'a pas de piste de reference : il affiche le seuil comme parametre de la
 * VUE, pas d'une ligne. Extension additive du meme parametre de filiale,
 * aucune nouvelle colonne ni nouvelle table (docs/schema-donnees.md ligne
 * 162 inchangee) — cf. rapport de livraison dev-frontend, ecran s26.
 */
class TotauxPipelineResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'pipeline_brut' => $this->resource['pipeline_brut'],
            'pipeline_pondere' => $this->resource['pipeline_pondere'],
            'nb_pistes' => $this->resource['nb_pistes'],
            'delai_score_perime_jours' => $this->resource['delai_score_perime_jours'],
            'couverture' => null,
        ];
    }
}
