<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\Concerns\FormateDate;
use Modules\Core\Models\Utilisateur;

/**
 * API-L1 components.schemas.Utilisateur — « ce schema ne porte ni mot de
 * passe, ni hachage, ni jeton — jamais, sous aucun nom » (CA-13). Liste
 * blanche stricte : seuls les champs ci-dessous sont exposes, quoi que le
 * modele porte par ailleurs.
 *
 * `filiale` et `equipe` doivent etre eager-charges par l'appelant
 * (with(['filiale', 'equipe', 'roles'])) : la Resource ne requete jamais la
 * base (CLAUDE.md § 4).
 *
 * @mixin Utilisateur
 */
class UtilisateurResource extends JsonResource
{
    use FormateDate;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nom' => $this->nom,
            'prenom' => $this->prenom,
            'email' => $this->email,
            'telephone' => $this->telephone,
            'fonction' => $this->fonction,
            'filiale' => $this->whenLoaded(
                'filiale',
                fn () => $this->filiale === null ? null : new FilialeResumeResource($this->filiale),
            ),
            'equipe' => $this->whenLoaded(
                'equipe',
                fn () => $this->equipe === null ? null : new EquipeResumeResource($this->equipe),
            ),
            'roles' => $this->getRoleNames()->values()->all(),
            'taux_remise_max' => $this->taux_remise_max === null ? null : (float) $this->taux_remise_max,
            // EF-1.6 reporte (reserve R-02) : migre et inexploite, toujours false.
            'deux_facteurs' => false,
            'actif' => $this->actif,
            'derniere_connexion_at' => $this->dateVersJson($this->derniere_connexion_at),
            'created_at' => $this->dateVersJson($this->created_at),
            'updated_at' => $this->dateVersJson($this->updated_at),
        ];
    }
}
