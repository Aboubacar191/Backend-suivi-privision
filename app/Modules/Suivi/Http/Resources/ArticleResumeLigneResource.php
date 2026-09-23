<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Suivi\Models\Article;

/**
 * API-L4 components.schemas.ArticleResumeLigne — projection MINIMALE d'un
 * article rendue sur une ligne de devis, a la SEULE fin de tracabilite et de
 * controle RG-31. Liste BLANCHE stricte (CLAUDE.md § 4) : n'expose NI
 * prix_ht, NI prix_plancher, NI prix_revient, NI taux_tva — ces valeurs
 * lues au moment de l'affichage contrediraient RG-30 en montrant le
 * catalogue COURANT a cote d'un document FIGE (ADR-L4-03). Le client ne lit
 * RIEN de commercial ici : la designation, le prix et la TVA a afficher
 * sont ceux de la LIGNE (voir LigneDevisResource).
 *
 * @mixin Article
 */
class ArticleResumeLigneResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'actif' => $this->actif,
        ];
    }
}
