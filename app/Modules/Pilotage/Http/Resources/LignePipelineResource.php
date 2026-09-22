<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\UtilisateurResumeResource;

/**
 * API-L5 components.schemas.LignePipeline (EF-P5.4, EF-P5.5). $resource
 * ATTENDU (construit par Modules\Pilotage\Http\Controllers\
 * PipelineController a partir de Pilotage\Services\VuePipeline::composer(),
 * deja livre et APPELE en forme GROUPEE, jamais reecrit) : un tableau
 * associatif portant piste, ligne_offre, commercial, date_entree, etape,
 * concurrence_a_entree, probabilite_base, plafond, probabilite, score,
 * date_dernier_score, score_perime, valeur_piste, source_valeur, ca_pondere.
 * Cette Resource ne recalcule rien.
 */
class LignePipelineResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return [
            'piste' => new PisteResumeResource($r['piste']),
            'ligne_offre' => new LigneOffreResumeResource($r['ligne_offre']),
            'commercial' => $r['commercial'] === null ? null : new UtilisateurResumeResource($r['commercial']),
            'date_entree' => $r['date_entree'],
            'etape' => $r['etape'] === null ? null : new EtapeResumeResource($r['etape']),
            'concurrence_a_entree' => $r['concurrence_a_entree'],
            'probabilite_base' => $r['probabilite_base'],
            'plafond' => $r['plafond'],
            'probabilite' => $r['probabilite'],
            'score' => $r['score'],
            'date_dernier_score' => $r['date_dernier_score'],
            'score_perime' => $r['score_perime'],
            'valeur_piste' => $r['valeur_piste'],
            'source_valeur' => $r['source_valeur'],
            'ca_pondere' => $r['ca_pondere'],
        ];
    }
}
