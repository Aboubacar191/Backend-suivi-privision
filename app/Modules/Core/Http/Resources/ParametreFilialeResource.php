<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\Filiale;

/**
 * Ecran s34 « Paramétrage de la filiale » — GET /filiales/{id}/parametres.
 *
 * PERIMETRE DESORMAIS COMPLET (mission dev-backend, ecrans 95/96/97
 * « Parametrage ») : les TREIZE cles de la liste blanche de
 * core_parametre_filiale (docs/schema-donnees.md lignes 148-164) sont
 * projetees, et non plus quatre. Le perimetre restreint d'origine (« les
 * neuf autres cles n'ont pas d'ecran qui les consomme ») ne tient plus :
 * les ecrans 95 (modele de devis), 96 (textes types) et surtout 97 (seuils
 * et regles) consomment desormais l'ensemble de la liste blanche.
 *
 * seuil_validation_devis_niveau_1 et _2 PEUVENT ETRE NULL dans cette
 * reponse : ce sont les deux seules cles sans defaut documente
 * (docs/schema-donnees.md lignes 174-176, RG-31) — un null signifie « la
 * filiale n'a pas encore saisi ce seuil », ce n'est jamais fabrique ici.
 *
 * $resource attendu : ['filiale' => Filiale, 'valeurs' => array{
 *   delai_modification_activite_heures: int, delai_piste_dormante_jours: int,
 *   delai_relance_avant_echeance_jours: int, delai_client_ancien_mois: int,
 *   validation_conversion_active: bool, delai_compte_non_travaille_jours: int,
 *   seuil_validation_devis_niveau_1: ?int, seuil_validation_devis_niveau_2: ?int,
 *   lignes_libres_autorisees: bool, delai_score_perime_jours: int,
 *   duree_comptabilisation_mois: int, seuil_ecart_hypothese_pct: string,
 *   seuil_ecart_alerte_pct: string}]
 * — deja assemble par Modules\Core\Http\Controllers\ParametreFilialeController,
 * cette classe ne fait que projeter (CLAUDE.md § 4).
 */
class ParametreFilialeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Filiale $filiale */
        $filiale = $this->resource['filiale'];
        /** @var array<string, int|string|bool|null> $valeurs */
        $valeurs = $this->resource['valeurs'];

        return [
            'data' => [
                'filiale_id' => $filiale->getKey(),
                ...$valeurs,
            ],
        ];
    }
}
