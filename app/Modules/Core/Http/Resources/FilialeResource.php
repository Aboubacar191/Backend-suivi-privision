<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;
use Modules\Core\Models\Filiale;

/**
 * API-L1 components.schemas.Filiale — liste blanche des champs publics.
 *
 * @mixin Filiale
 */
class FilialeResource extends JsonResource
{
    private const DUREE_VALIDITE_LOGO_SECONDES = 900;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // RUPTURE (version 1.7.0, docs/decisions.md du 22/10/2026) —
        // logo_path NE SORT PLUS JAMAIS DE CETTE RESOURCE (CLAUDE.md § 4,
        // aucune entite brute en sortie) : remplace par logo_url/
        // logo_url_expire_at, URL SIGNEE RECALCULEE A CHAQUE SERIALISATION,
        // jamais stockee. MEME PATRON EXACT QUE
        // Modules\Suivi\Http\Resources\ModeleDevisResource.logo_url (lu
        // avant d'ecrire ce bloc).
        $logoPath = $this->logo_path;
        $logoExpireAt = $logoPath !== null
            ? now()->addSeconds(self::DUREE_VALIDITE_LOGO_SECONDES)
            : null;

        return [
            'id' => $this->id,
            'groupe_id' => $this->groupe_id,
            'code' => $this->code,
            'raison_sociale' => $this->raison_sociale,
            'pays' => $this->pays,
            // ADDENDUM (mission BI dirigeant_groupe, 14/10/2026, decision
            // utilisateur explicite, docs/decisions.md).
            'ville' => $this->ville,
            'devise' => $this->devise,
            'rccm' => $this->rccm,
            'compte_contribuable' => $this->compte_contribuable,
            'adresse' => $this->adresse,
            'telephone' => $this->telephone,
            'email' => $this->email,
            'logo_url' => $logoPath !== null
                ? URL::temporarySignedRoute('filiales.logo', $logoExpireAt, ['id' => $this->id])
                : null,
            'logo_url_expire_at' => $logoExpireAt?->toJSON(),
            'actif' => $this->actif,
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
            // ADDENDUM (mission dev-backend, ecran admin_groupe
            // /filiales-groupe, 15/10/2026, docs/decisions.md) — null sauf
            // decoration explicite par FilialeController::index()
            // (?avec_statistiques_administration=1, FilialePolicy::
            // voirIndicateursGroupe) : voir Modules\Core\Models\Filiale::
            // $statistiquesAdministration, une PROPRIETE PHP ordinaire,
            // jamais une colonne core_filiale.
            'statistiques_administration' => $this->statistiquesAdministration,
        ];
    }
}
