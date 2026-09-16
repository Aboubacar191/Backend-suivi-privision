<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use Modules\Core\Http\Resources\Concerns\FormateDate;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * API-L1 components.schemas.ProfilUtilisateur — US-15, CA-13. Ne contient
 * JAMAIS le hachage du mot de passe ni aucun jeton (liste blanche stricte).
 *
 * $resource attendu : la forme rendue par Modules\Core\Services\ServiceProfil::pour().
 */
class ProfilUtilisateurResource extends JsonResource
{
    use FormateDate;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Utilisateur $utilisateur */
        $utilisateur = $this->resource['utilisateur'];
        /** @var Collection<int, Filiale> $perimetre */
        $perimetre = $this->resource['perimetre'];
        /** @var Filiale|null $filialeContexte */
        $filialeContexte = $this->resource['filiale_contexte'];

        return [
            'id' => $utilisateur->id,
            'nom' => $utilisateur->nom,
            'prenom' => $utilisateur->prenom,
            'email' => $utilisateur->email,
            'telephone' => $utilisateur->telephone,
            'fonction' => $utilisateur->fonction,
            'filiale' => $utilisateur->filiale === null ? null : (new FilialeResumeResource($utilisateur->filiale))->toArray($request),
            'equipe' => $utilisateur->equipe === null ? null : (new EquipeResumeResource($utilisateur->equipe))->toArray($request),
            'roles' => $utilisateur->getRoleNames()->values()->all(),
            'taux_remise_max' => $utilisateur->taux_remise_max === null ? null : (float) $utilisateur->taux_remise_max,
            'deux_facteurs' => false,
            'actif' => $utilisateur->actif,
            'derniere_connexion_at' => $this->dateVersJson($utilisateur->derniere_connexion_at),
            'filiale_contexte' => $filialeContexte === null ? null : (new FilialeResumeResource($filialeContexte))->toArray($request),
            'perimetre' => $perimetre->map(fn (Filiale $filiale): array => (new FilialeResumeResource($filiale))->toArray($request))->values()->all(),
            'modules_par_filiale' => $this->resource['modules_par_filiale'],
        ];
    }
}
