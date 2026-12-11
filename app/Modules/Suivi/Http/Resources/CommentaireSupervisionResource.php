<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Suivi\Models\CommentaireSupervision;

/**
 * Mission BACKEND-suivi (13/10/2026) — API-L3 components.schemas.
 * CommentaireSupervision (contrat qui fait foi : voir le docblock de
 * Modules\Suivi\Http\Controllers\CommentaireSupervisionController pour la
 * divergence signalee avec l'intuition initiale API-L2). LISTE BLANCHE
 * (CLAUDE.md § 4) : auteur_id n'est jamais expose brut, seul un resume
 * {id, nom, prenom} de l'auteur l'est, charge par le controleur
 * (with('auteur')) avant construction.
 *
 * @mixin CommentaireSupervision
 */
class CommentaireSupervisionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'piste_id' => $this->piste_id,
            'texte' => $this->texte,
            'auteur' => $this->whenLoaded('auteur', fn () => [
                'id' => $this->auteur->id,
                'nom' => $this->auteur->nom,
                'prenom' => $this->auteur->prenom,
            ]),
            'created_at' => $this->created_at->toJSON(),
        ];
    }
}
