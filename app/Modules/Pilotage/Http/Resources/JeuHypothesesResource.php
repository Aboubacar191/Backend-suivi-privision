<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\UtilisateurResumeResource;
use Modules\Pilotage\Models\JeuHypotheses;

/**
 * API-L6 components.schemas.JeuHypotheses. PRESENCE DES TROIS COLLECTIONS,
 * REGLE UNIQUE ET SANS EXCEPTION (docblock du schema) : lignes[], mensuel[]
 * et commerciaux[] sont PRESENTS uniquement quand $avecDetail vaut true
 * (reponse 201 de creerJeuHypotheses, et GET ?detail=complet) ; ABSENTS
 * partout ailleurs. AUCUNE COLONNE DERIVEE n'est publiee ici (cascade,
 * rythme, valeur observee, statut de periode) : elles ont leurs propres
 * chemins (ADR-L6-03).
 *
 * @mixin JeuHypotheses
 */
class JeuHypothesesResource extends JsonResource
{
    public function __construct($resource, private readonly bool $avecDetail = false)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $donnees = [
            'id' => $this->id,
            'libelle' => $this->libelle,
            'date_debut' => $this->date_debut->toDateString(),
            'date_fin' => $this->date_fin->toDateString(),
            'objectif_ca' => $this->objectif_ca,
            'taux_closing' => $this->taux_closing,
            'taux_piste_offre' => $this->taux_piste_offre,
            'rdv_moyens_par_offre' => $this->rdv_moyens_par_offre,
            'scenario' => $this->scenario,
            'statut' => $this->statut,
            'valide_par' => $this->valideur !== null ? new UtilisateurResumeResource($this->valideur) : null,
            'valide_at' => $this->valide_at?->toJSON(),
            'commentaire' => $this->commentaire,
            'revision_de_id' => $this->revision_de_id,
            'created_at' => $this->created_at->toJSON(),
            'updated_at' => $this->updated_at->toJSON(),
        ];

        if (! $this->avecDetail) {
            return $donnees;
        }

        $donnees['lignes'] = $this->lignes
            ->map(static fn ($ligne): array => [
                'ligne_offre' => new LigneOffreResumeResource($ligne->ligneOffre),
                'part' => $ligne->part,
                'ticket_moyen' => $ligne->ticket_moyen,
            ])
            ->values()
            ->all();

        $donnees['mensuel'] = $this->repartitionMensuelle
            ->sortBy(static fn ($mois) => $mois->mois->toDateString())
            ->map(static fn ($mois): array => [
                'mois' => $mois->mois->toDateString(),
                'poids' => $mois->poids,
            ])
            ->values()
            ->all();

        $donnees['commerciaux'] = $this->repartitionCommercial
            ->map(static fn ($commercial): array => [
                'utilisateur' => new UtilisateurResumeResource($commercial->utilisateur),
                'part' => $commercial->part,
            ])
            ->values()
            ->all();

        return $donnees;
    }
}
