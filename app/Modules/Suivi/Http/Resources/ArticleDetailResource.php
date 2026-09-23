<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;

/**
 * API-L4 components.schemas.ArticleDetail — Article AVEC prix_revient.
 * Rendue EXCLUSIVEMENT aux comptes portant responsable_commercial ou
 * dg_filiale, par decision du CONTROLEUR (Modules\Suivi\Http\Controllers\
 * ArticleController), jamais par un parametre de requete
 * (ARCHI-L4 conventions.confidentialite_du_prix_de_revient).
 *
 * ETEND ArticleResource plutot que de dupliquer sa liste de champs : la
 * classe MERE reste la liste blanche de reference, celle-ci n'AJOUTE qu'un
 * seul champ explicitement.
 */
class ArticleDetailResource extends ArticleResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'prix_revient' => $this->prix_revient,
        ];
    }
}
