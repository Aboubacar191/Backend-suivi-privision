<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use Modules\Pilotage\Models\LigneOffre;

/**
 * API-L6 components.schemas.SimulationCascade — POST /pilotage/cascade/simuler
 * (EF-P7.9, ARB-L6-11). 'persiste' est TOUJOURS false (champ constant) :
 * AUCUNE ecriture n'a eu lieu, Pilotage\Services\CalculCascade etant une
 * FONCTION PURE qui ne lit ni n'ecrit aucune table.
 *
 * $resource EST UN TABLEAU ASSOCIATIF :
 *   objectifCa: int (entree de la simulation, pour deriver ca_implicite),
 *   resultat: le tableau rendu par CalculCascade::calculer() — SES lignes
 *   NE PORTENT PAS part/ticket_moyen (CalculCascade ne les recopie pas) —,
 *   lignesEntree: Collection<int, array{ligne_offre_id:int, part:string,
 *   ticket_moyen:int}> indexee par ligne_offre_id, source de part et
 *   ticket_moyen pour chaque LigneCascade rendue,
 *   lignesOffre: Collection<int, LigneOffre> indexee par id.
 */
class SimulationCascadeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $objectifCa = (int) $this->resource['objectifCa'];
        /** @var array{lignes: list<array{ligne_offre_id:int, objectif_ligne:int, affaires:int, offres:int, pipeline_requis:int, rdv_requis:int, pistes_requises:int}>, total: array<string, int>, ecart: array{fcfa: int, ratio: string}} $resultat */
        $resultat = $this->resource['resultat'];
        /** @var Collection<int, array{ligne_offre_id:int, part:string, ticket_moyen:int}> $lignesEntree */
        $lignesEntree = $this->resource['lignesEntree'];
        /** @var Collection<int, LigneOffre> $lignesOffre */
        $lignesOffre = $this->resource['lignesOffre'];

        return [
            'persiste' => false,
            'lignes' => collect($resultat['lignes'])
                ->map(static function (array $ligne) use ($lignesEntree, $lignesOffre): array {
                    $entree = $lignesEntree->get($ligne['ligne_offre_id']);

                    return [
                        'ligne_offre' => new LigneOffreResumeResource($lignesOffre->get($ligne['ligne_offre_id'])),
                        'part' => $entree['part'] ?? null,
                        'ticket_moyen' => $entree['ticket_moyen'] ?? null,
                        'objectif_ligne' => $ligne['objectif_ligne'],
                        'affaires' => $ligne['affaires'],
                        'offres' => $ligne['offres'],
                        'pipeline_requis' => $ligne['pipeline_requis'],
                        'rdv_requis' => $ligne['rdv_requis'],
                        'pistes_requises' => $ligne['pistes_requises'],
                    ];
                })
                ->values()
                ->all(),
            'total' => $resultat['total'],
            'ecart_arrondi' => [
                'objectif_ca' => $objectifCa,
                'ca_implicite' => $objectifCa + $resultat['ecart']['fcfa'],
                'ecart_absolu' => $resultat['ecart']['fcfa'],
                'ecart_relatif' => $resultat['ecart']['ratio'],
            ],
        ];
    }
}
