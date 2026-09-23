<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\ReferentielResumeResource;
use Modules\Suivi\Models\Article;

/**
 * API-L4 components.schemas.Article — projection rendue a un compte portant
 * le role 'commercial' (ArticlePolicy::viewAny). Liste BLANCHE stricte
 * (CLAUDE.md § 4) : prix_revient N'Y FIGURE PAS — meme patron que
 * mot_de_passe_hache (ARCHI-L4 conventions.confidentialite_du_prix_de_revient).
 * Voir Modules\Suivi\Http\Resources\ArticleDetailResource pour la
 * projection avec prix_revient.
 *
 * prix_ht et prix_plancher sont des ENTIERS FCFA (cast 'integer' du
 * modele) ; taux_tva et remise_max sont des CHAINES decimales a deux
 * decimales (cast 'string', ADR-L4-01) : aucune conversion ici, la Resource
 * rend tel quel ce que le modele porte deja.
 *
 * La relation categorieSolution DOIT etre chargee par le controleur
 * (with()/loadMissing()) avant construction : aucune requete ici.
 *
 * @mixin Article
 */
class ArticleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'designation' => $this->designation,
            'description' => $this->description,
            'type' => $this->type,
            'unite' => $this->unite,
            'categorie_solution' => $this->categorieSolution === null ? null : new ReferentielResumeResource($this->categorieSolution),
            'prix_ht' => $this->prix_ht,
            'taux_tva' => $this->taux_tva,
            'prix_plancher' => $this->prix_plancher,
            'remise_max' => $this->remise_max,
            'recurrent' => $this->recurrent,
            'periodicite' => $this->periodicite,
            'duree_engagement_defaut' => $this->duree_engagement_defaut,
            'actif' => $this->actif,
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}
