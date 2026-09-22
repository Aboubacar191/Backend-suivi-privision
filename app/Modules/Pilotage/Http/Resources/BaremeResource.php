<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\UtilisateurResumeResource;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\GrilleScoring;

/**
 * API-L5 components.schemas.Bareme — UNE VERSION de bareme d'entree OU de
 * grille de scoring (ARB-L5-03). 'type' est le DISCRIMINANT obligatoire :
 * les bigserial des deux tables se chevauchent, un identifiant seul ne
 * designe rien dans cet espace de nommage.
 *
 * Les relations (etapes ; criteres.options) sont TOUJOURS chargees par le
 * controleur (loadMissing/with) avant construction : cette Resource n'emet
 * aucune requete. 'somme_maxima' est RECALCULEE A LA LECTURE (aide a la
 * saisie sur un brouillon), jamais stockee.
 *
 * @mixin BaremeEntree|GrilleScoring
 */
class BaremeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $estGrille = $this->resource instanceof GrilleScoring;

        return [
            'id' => $this->id,
            'type' => $estGrille ? 'scoring' : 'entree',
            'version' => $this->version,
            'date_effet' => $this->date_effet?->toDateString(),
            'statut' => $this->statut,
            'score_min' => $estGrille ? $this->score_min : null,
            'auteur' => $this->auteur === null ? null : new UtilisateurResumeResource($this->auteur),
            'etapes' => $estGrille ? null : EtapeBaremeResource::collection($this->whenLoaded('etapes')),
            'criteres' => $estGrille ? CritereScoringResource::collection($this->whenLoaded('criteres')) : null,
            'somme_maxima' => $estGrille ? $this->sommeMaxima() : null,
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }

    /**
     * RG-P06, ARCHI-L5 § Bareme.somme_maxima — aide a la saisie, pas une
     * colonne : recalculee a chaque lecture pour montrer l'ecart a 100 avant
     * l'activation. Aucune arithmetique de probabilite ici (des points
     * entiers 0..100), donc aucune regle ADR-L5-01 ne s'applique.
     */
    private function sommeMaxima(): ?int
    {
        if (! $this->resource instanceof GrilleScoring || ! $this->relationLoaded('criteres')) {
            return null;
        }

        $somme = 0;

        foreach ($this->criteres as $critere) {
            if (! $critere->relationLoaded('options') || $critere->options->isEmpty()) {
                continue;
            }

            $somme += (int) $critere->options->max('points');
        }

        return $somme;
    }
}
