<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\Referentiel;

/**
 * API-L2 components.schemas.ReferentielResume — projection minimale {id,
 * libelle} d'un element de referentiel de filiale (origine_contact,
 * motif_perte, type_activite, categorie_solution, fonction_decisionnelle),
 * utilisee des qu'un referentiel apparait en imbrique dans une autre
 * ressource (Piste.origine_contact, Piste.motif, Contact.fonction_decisionnelle,
 * Activite.type_activite).
 *
 * @mixin Referentiel
 */
class ReferentielResumeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'libelle' => $this->libelle,
        ];
    }
}
