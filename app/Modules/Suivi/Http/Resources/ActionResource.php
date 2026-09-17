<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Modules\Core\Http\Resources\UtilisateurResumeResource;
use Modules\Suivi\Models\ActionSuivi;

/**
 * Mission BACKEND-L3c2 — API-L3 components.schemas.Action. Liste BLANCHE
 * stricte (CLAUDE.md § 4) : seuls les champs du contrat sortent.
 *
 * filiale_id est DERIVEE du parent (piste ou affectation) par
 * Modules\Suivi\Services\ActionSuivi::creer, jamais de l'utilisateur
 * authentifie — rendue ici pour tracabilite, jamais acceptee en entree.
 *
 * en_retard est CALCULE A LA LECTURE, jamais stocke : DEFINITION UNIQUE,
 * partagee avec le filtre en_retard de GET /suivi/actions
 * (Modules\Suivi\Models\ActionSuivi::STATUTS_OUVERTS, source unique reprise
 * par Suivi\Services\ChargePortefeuille) — deux implementations de cette
 * regle produiraient deux chiffres differents sur deux ecrans.
 *
 * Les relations piste.tiers/responsable/assignePar sont TOUJOURS chargees
 * par le controleur (loadMissing) avant construction : aucune requete ici.
 *
 * @mixin ActionSuivi
 */
class ActionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'filiale_id' => $this->filiale_id,
            'piste' => $this->piste === null ? null : new PisteResumeResource($this->piste),
            'affectation_id' => $this->affectation_id,
            'libelle' => $this->libelle,
            'echeance' => $this->echeance->toDateString(),
            'priorite' => $this->priorite,
            'statut' => $this->statut,
            'nb_reports' => $this->nb_reports,
            'motif' => $this->motif,
            'responsable' => new UtilisateurResumeResource($this->responsable),
            'assigne_par' => $this->assignePar === null ? null : new UtilisateurResumeResource($this->assignePar),
            'activite_origine_id' => $this->activite_origine_id,
            'activite_realisation_id' => $this->activite_realisation_id,
            'en_retard' => $this->enRetard(),
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }

    /**
     * API-L3 Action.en_retard : « statut dans { a_faire, en_cours } ET
     * echeance < aujourd'hui ». Une action terminee n'est jamais en retard.
     */
    private function enRetard(): bool
    {
        return in_array($this->statut, ActionSuivi::STATUTS_OUVERTS, true)
            && $this->echeance->lt(Carbon::today());
    }
}
