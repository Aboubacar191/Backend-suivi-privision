<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\Concerns\FormateDate;
use Modules\Core\Models\Referentiel;
use Modules\Core\Models\TypeActivite;

/**
 * API-L1 components.schemas.ElementReferentiel / TypeActivite — ADR-L1-06 :
 * UNE seule Resource pour les cinq referentiels, compte_rdv n'apparaissant
 * que pour Modules\Core\Models\TypeActivite (allOf du schema OpenAPI).
 *
 * @mixin Referentiel
 */
class ElementReferentielResource extends JsonResource
{
    use FormateDate;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Modules\Core\Models\Referentiel (gele) declare un docblock
        // @property EXPLICITE qui ne liste pas created_at/updated_at :
        // Larastan le traite comme la liste EXHAUSTIVE des proprietes
        // magiques de la classe et refuse $this->created_at (« Access to
        // an undefined property »). getAttribute() est une methode
        // REELLEMENT declaree par Illuminate\Database\Eloquent\Model ;
        // elle contourne cette limitation sans toucher au modele gele.
        $donnees = [
            'id' => $this->id,
            'filiale_id' => $this->filiale_id,
            'libelle' => $this->libelle,
            'ordre' => $this->ordre,
            'actif' => $this->actif,
            'created_at' => $this->dateVersJson($this->resource->getAttribute('created_at')),
            'updated_at' => $this->dateVersJson($this->resource->getAttribute('updated_at')),
        ];

        if ($this->resource instanceof TypeActivite) {
            $donnees['compte_rdv'] = $this->resource->compte_rdv;
        }

        return $donnees;
    }
}
