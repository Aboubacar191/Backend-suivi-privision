<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\UtilisateurResumeResource;
use Modules\Pilotage\Models\EntreePipeline;

/**
 * API-L5 components.schemas.EntreePipeline (RG-P03, RG-P04, RG-P05,
 * EF-P3.4, EF-P3.6, EF-P5.3). $resource ATTENDU (construit par le
 * controleur, jamais recalcule ici) : array{entree: EntreePipeline,
 * probabilite: ?string, valeur_piste: int, source_valeur: string,
 * ca_pondere: int} — probabilite COURANTE (ADR-L5-08, RECALCULEE a chaque
 * lecture, JAMAIS STOCKEE, produite par Pilotage\Services\CalculProbabilite)
 * et valeur/source/ca_pondere (Pilotage\Services\ValeurPiste et
 * Pilotage\Services\HistoriqueProbabilite::caPondere), TOUS deja calcules
 * par le controleur AVANT construction : cette Resource n'emet ni ne
 * recalcule rien, elle liste blanche (CLAUDE.md § 4).
 *
 * probabilite_base et plafond sortent en CHAINES A QUATRE DECIMALES
 * (ADR-L5-01) : le modele les caste deja en 'string', jamais un float.
 */
class EntreePipelineResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var EntreePipeline $entree */
        $entree = $this->resource['entree'];

        return [
            'id' => $entree->id,
            'piste' => new PisteResumeResource($entree->piste),
            'ligne_offre' => new LigneOffreResumeResource($entree->ligneOffre),
            'bareme' => new VersionResumeResource($entree->bareme),
            'etape' => new EtapeResumeResource($entree->etapeBareme),
            'concurrence_a_entree' => $entree->concurrence_a_entree,
            'probabilite_base' => $entree->probabilite_base,
            'plafond' => $entree->plafond,
            'montant_estime' => $entree->montant_estime,
            'date_entree' => $entree->date_entree->toDateString(),
            'auteur' => $entree->auteur === null ? null : new UtilisateurResumeResource($entree->auteur),
            'corrige_par' => $entree->corrigePar === null ? null : new UtilisateurResumeResource($entree->corrigePar),
            'motif_correction' => $entree->motif_correction,
            'probabilite' => $this->resource['probabilite'],
            'valeur_piste' => $this->resource['valeur_piste'],
            'source_valeur' => $this->resource['source_valeur'],
            'ca_pondere' => $this->resource['ca_pondere'],
            'created_at' => $entree->created_at?->toJSON(),
            'updated_at' => $entree->updated_at?->toJSON(),
        ];
    }
}
