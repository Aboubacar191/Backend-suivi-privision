<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L5 components.schemas.DetailProbabilite (RG-P08, RG-P09, RG-P11,
 * RG-P13). $resource ENTIEREMENT CONSTRUIT par le controleur, TOUJOURS a
 * partir de valeurs deja calculees par les Services (CalculProbabilite,
 * ValeurPiste) : cette Resource ne recalcule rien, elle liste blanche
 * (CLAUDE.md § 4).
 */
class DetailProbabiliteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return [
            'piste_id' => $r['piste_id'],
            'statut_piste' => $r['statut_piste'],
            'au_pipeline' => $r['au_pipeline'],
            'probabilite' => $r['probabilite'],
            'source' => $r['source'],
            'probabilite_base' => $r['probabilite_base'],
            'plafond' => $r['plafond'],
            'base_corrigee' => $r['base_corrigee'],
            'motif_correction' => $r['motif_correction'],
            'bareme' => $r['bareme'] === null ? null : new VersionResumeResource($r['bareme']),
            'etape' => $r['etape'] === null ? null : new EtapeResumeResource($r['etape']),
            'concurrence_a_entree' => $r['concurrence_a_entree'],
            'derniere_evaluation' => $r['derniere_evaluation'] === null ? null : new EvaluationResource($r['derniere_evaluation']),
            'score' => $r['score'],
            'score_min' => $r['score_min'],
            'progression' => $r['progression'],
            'bornage_bas_applique' => $r['bornage_bas_applique'],
            'grille_degeneree' => $r['grille_degeneree'],
            'valeur_piste' => $r['valeur_piste'],
            'source_valeur' => $r['source_valeur'],
            'ca_pondere' => $r['ca_pondere'],
            'score_perime' => $r['score_perime'],
            'delai_score_perime_jours' => $r['delai_score_perime_jours'],
            'rdv_qualifies' => $r['rdv_qualifies'],
        ];
    }
}
