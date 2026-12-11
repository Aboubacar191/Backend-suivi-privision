<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Models\Activite;

/**
 * API-L2 components.schemas.Activite. modifiable_jusqu_a est CALCULE ici a
 * partir du parametre de filiale (Modules\Core\Contracts\ResolveurParametreFiliale,
 * meme source que Modules\Core\Services\EnregistrementActivite) : un calcul
 * de lecture pure, sans effet de bord ni acces base au-dela de ce parametre
 * deja resolu par le conteneur, rendu pour que le CLIENT affiche le bon
 * bouton — jamais pour qu'il decide a la place du serveur (le serveur
 * revalide de toute facon a l'ecriture).
 *
 * @mixin Activite
 */
class ActiviteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'filiale_id' => $this->filiale_id,
            'piste_id' => $this->piste_id,
            'tiers_id' => $this->tiers_id,
            // Correctif audit-UX F-03 — la fiche detail n'affichait que les
            // identifiants bruts (piste_id/tiers_id), jamais leur intitule /
            // raison sociale, alors que les deux relations existent deja sur
            // Activite (Modules\Core\Models\Activite::piste()/tiers()) :
            // crm-b2b-frontend les attend deja sous ces memes noms
            // (activite-liste.component.ts lit `a.piste?.titre` et
            // `a.nom_compte`), seule la Resource ne les projetait pas.
            'piste' => $this->whenLoaded(
                'piste',
                fn () => $this->piste === null ? null : [
                    'id' => (string) $this->piste->id,
                    'titre' => $this->piste->intitule,
                ],
            ),
            'nom_compte' => $this->whenLoaded('tiers', fn () => $this->tiers?->raison_sociale),
            'type_activite' => $this->whenLoaded(
                'typeActivite',
                fn () => $this->typeActivite === null ? null : new ReferentielResumeResource($this->typeActivite),
            ),
            // Modules\Core\Models\Activite::$date_heure est NON NULLABLE
            // (@property Carbon, colonne timestampTz NOT NULL) : appel
            // direct, jamais nullsafe.
            'date_heure' => $this->date_heure->toJSON(),
            // Audit du 2026-12-02 — statut STOCKE (migration
            // 2026_12_02_000057), jamais recalcule ici : 'planifie' tant que
            // non realisee/annulee, seul Core\Services\EnregistrementActivite
            // ecrit cette colonne.
            'statut' => $this->statut,
            'motif_annulation' => $this->motif_annulation,
            'duree_minutes' => $this->duree_minutes,
            'objet' => $this->objet,
            'compte_rendu' => $this->compte_rendu,
            'latitude' => $this->latitude === null ? null : (float) $this->latitude,
            'longitude' => $this->longitude === null ? null : (float) $this->longitude,
            'auteur' => $this->whenLoaded(
                'auteur',
                fn () => $this->auteur === null ? null : new UtilisateurResumeResource($this->auteur),
            ),
            'correctif_de_id' => $this->correctif_de_id,
            'modifiable_jusqu_a' => $this->calculerModifiableJusquA(),
            'participants' => $this->whenLoaded(
                'participants',
                fn () => ParticipantActiviteResource::collection($this->participants),
            ),
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }

    private function calculerModifiableJusquA(): ?string
    {
        if ($this->created_at === null) {
            return null;
        }

        $delaiHeures = app(ResolveurParametreFiliale::class)->delaiModificationActiviteHeures($this->filiale_id);

        return $this->created_at->copy()->addHours($delaiHeures)->toJSON();
    }
}
