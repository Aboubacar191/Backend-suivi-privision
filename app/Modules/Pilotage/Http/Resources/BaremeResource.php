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
        $bareme = $this->resource;

        if ($bareme instanceof GrilleScoring) {
            return $this->pourGrille($bareme);
        }

        /** @var BaremeEntree $bareme */
        return $this->pourBaremeEntree($bareme);
    }

    /**
     * @return array<string, mixed>
     */
    private function pourBaremeEntree(BaremeEntree $bareme): array
    {
        return [
            'id' => $bareme->id,
            'type' => 'entree',
            'version' => $bareme->version,
            'date_effet' => $bareme->date_effet?->toDateString(),
            'statut' => $bareme->statut,
            'score_min' => null,
            'auteur' => $bareme->auteur === null ? null : new UtilisateurResumeResource($bareme->auteur),
            'etapes' => EtapeBaremeResource::collection($bareme->relationLoaded('etapes') ? $bareme->etapes : []),
            'criteres' => null,
            'somme_maxima' => null,
            'created_at' => $bareme->created_at?->toJSON(),
            'updated_at' => $bareme->updated_at?->toJSON(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pourGrille(GrilleScoring $grille): array
    {
        return [
            'id' => $grille->id,
            'type' => 'scoring',
            'version' => $grille->version,
            'date_effet' => $grille->date_effet?->toDateString(),
            'statut' => $grille->statut,
            'score_min' => $grille->score_min,
            'auteur' => $grille->auteur === null ? null : new UtilisateurResumeResource($grille->auteur),
            'etapes' => null,
            'criteres' => CritereScoringResource::collection($grille->relationLoaded('criteres') ? $grille->criteres : []),
            'somme_maxima' => $this->sommeMaxima($grille),
            'created_at' => $grille->created_at?->toJSON(),
            'updated_at' => $grille->updated_at?->toJSON(),
        ];
    }

    /**
     * RG-P06, ARCHI-L5 § Bareme.somme_maxima — aide a la saisie, pas une
     * colonne : recalculee a chaque lecture pour montrer l'ecart a 100 avant
     * l'activation. Aucune arithmetique de probabilite ici (des points
     * entiers 0..100), donc aucune regle ADR-L5-01 ne s'applique.
     */
    private function sommeMaxima(GrilleScoring $grille): ?int
    {
        if (! $grille->relationLoaded('criteres')) {
            return null;
        }

        $somme = 0;

        foreach ($grille->criteres as $critere) {
            if (! $critere->relationLoaded('options') || $critere->options->isEmpty()) {
                continue;
            }

            $somme += (int) $critere->options->max('points');
        }

        return $somme;
    }
}
