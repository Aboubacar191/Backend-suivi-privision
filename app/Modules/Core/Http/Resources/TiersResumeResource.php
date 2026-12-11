<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\Tiers;

/**
 * API-L2 components.schemas.TiersResume — projection courte, utilisee dans
 * les listes de doublons et les rattachements (Piste.tiers notamment).
 *
 * AJOUT COMPATIBLE DU 12/10/2026 (mission BACKEND-suivi, ecart maquette 45
 * « Demandes d'attribution », sous-ligne « Secteur . Ville » du tiers
 * demande) : activite et ville, DEUX CHAMPS NULLABLES. Classe UNIQUE,
 * partagee par SEPT consommateurs (Core\PisteResource, Core\
 * PisteResumeResource, Pilotage\PisteResumeResource, Suivi\
 * PisteResumeResource, Core\TiersResumeResource lui-meme via d'autres
 * usages, Suivi\AffectationResource, Suivi\DemandeAttributionResource) :
 * l'ajout est OBSERVABLE PAR TOUS, chacun lit deja $this->tiers en ENTIER
 * (relation belongsTo non restreinte par select()), aucune requete
 * supplementaire n'est introduite ici.
 *
 * @mixin Tiers
 */
class TiersResumeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'raison_sociale' => $this->raison_sociale,
            'code_client' => $this->code_client,
            'rccm' => $this->rccm,
            'statut' => $this->statut,
            'activite' => $this->activite,
            'ville' => $this->ville,
        ];
    }
}
