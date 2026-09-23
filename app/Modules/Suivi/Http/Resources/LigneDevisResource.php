<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Suivi\Models\LigneDevis;

/**
 * API-L4 components.schemas.LigneDevis — RG-30 visible dans cette
 * projection : designation, prix_unitaire_ht et taux_tva sont RENDUS TELS
 * QUE PERSISTES sur la ligne (copies du catalogue a la creation, puis
 * eventuellement negociees), JAMAIS relus depuis l'article.
 *
 * 'recurrent' est un CHAMP DERIVE ET NON STOCKE (ARCHI-L4) : true si et
 * seulement si article_id IS NOT NULL ET l'article est recurrent — une
 * ligne LIBRE est TOUJOURS ponctuelle.
 *
 * La relation `article` DOIT etre chargee par le controleur (with()) avant
 * construction : aucune requete ici (memes conventions qu'ArticleResource).
 *
 * @mixin LigneDevis
 */
class LigneDevisResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'section' => $this->section,
            'designation' => $this->designation,
            'quantite' => $this->quantite,
            'prix_unitaire_ht' => $this->prix_unitaire_ht,
            'remise_pct' => $this->remise_pct,
            'taux_tva' => $this->taux_tva,
            'total_ht' => $this->total_ht,
            'ordre' => $this->ordre,
            'article' => $this->article === null ? null : new ArticleResumeLigneResource($this->article),
            'recurrent' => $this->article_id !== null && (bool) $this->article?->recurrent,
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}
