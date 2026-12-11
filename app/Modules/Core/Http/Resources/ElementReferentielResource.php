<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\Concerns\FormateDate;
use Modules\Core\Models\FonctionDecisionnelle;
use Modules\Core\Models\OrigineContact;
use Modules\Core\Models\Referentiel;
use Modules\Core\Models\TypeActivite;

/**
 * API-L1 components.schemas.ElementReferentiel / TypeActivite /
 * FonctionDecisionnelle / OrigineContact — ADR-L1-06 : UNE seule Resource
 * pour les cinq referentiels, compte_rdv/nb_activites n'apparaissant que
 * pour Modules\Core\Models\TypeActivite, nb_contacts que pour
 * Modules\Core\Models\FonctionDecisionnelle et nb_pistes que pour
 * Modules\Core\Models\OrigineContact (allOf du schema OpenAPI).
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

            // Ecran 90 « Parametrage de la filiale › Types d'activite »,
            // colonne « Utilisations ». COMPTE DERIVE (jamais stocke) :
            // alimente par Modules\Core\Services\ServiceRechercheReferentiel
            // ::liste() via withCount('activites') -> attribut magique
            // activites_count. Absent (store/update, qui ne passent pas par
            // ce withCount) -> 0, une ligne fraichement creee ou modifiee ne
            // peut par definition porter aucune activite deja enregistree.
            $donnees['nb_activites'] = (int) ($this->resource->activites_count ?? 0);
        }

        if ($this->resource instanceof FonctionDecisionnelle) {
            // Ecran 91 « Parametrage de la filiale › Fonctions
            // decisionnelles », colonne « Utilisations ». COMPTE DERIVE
            // (jamais stocke) : alimente par
            // Modules\Core\Services\ServiceRechercheReferentiel::liste()
            // via withCount('contacts') -> attribut magique contacts_count.
            // Absent (store/update, qui ne passent pas par ce withCount)
            // -> 0, une ligne fraichement creee ou modifiee ne peut par
            // definition porter aucun contact deja enregistre.
            $donnees['nb_contacts'] = (int) ($this->resource->contacts_count ?? 0);

            // Demande directe (hors maquette) — ecran 91, colonne « Code »
            // (PCA, DG, DF, DSI...). COLONNE REELLE (core.fonction_
            // decisionnelle.code), pas un compte derive : NULLABLE, aucun
            // backfill (cf. migration 2026_10_09_000055), peut donc sortir a
            // null tant qu'un administrateur ne l'a pas saisi.
            $donnees['code'] = $this->resource->code;
        }

        if ($this->resource instanceof OrigineContact) {
            // Ecran 92 « Parametrage de la filiale › Origines de contact »,
            // colonne « Utilisations ». COMPTE DERIVE (jamais stocke) :
            // alimente par
            // Modules\Core\Services\ServiceRechercheReferentiel::liste()
            // via withCount('pistes') -> attribut magique pistes_count.
            // Absent (store/update, qui ne passent pas par ce withCount)
            // -> 0, une ligne fraichement creee ou modifiee ne peut par
            // definition porter aucune piste deja enregistree.
            $donnees['nb_pistes'] = (int) ($this->resource->pistes_count ?? 0);
        }

        return $donnees;
    }
}
