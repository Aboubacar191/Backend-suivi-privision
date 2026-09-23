<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use Modules\Core\Http\Resources\UtilisateurResumeResource;
use Modules\Pilotage\Models\CascadeCalculee;
use Modules\Pilotage\Models\HypotheseLigne;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\RepartitionCommercial;
use Modules\Pilotage\Services\CalculCascade;

/**
 * API-L6 components.schemas.Cascade — GET /pilotage/cascade. Les lignes et
 * le total viennent de pilotage.cascade_calculee (persiste, FIGE avec son
 * jeu des l'activation, ET-P04). L'ECART D'ARRONDI et la DECLINAISON PAR
 * COMMERCIAL sont DERIVES A LA LECTURE (ADR-L6-03) : ils n'ont AUCUNE
 * colonne, et les deux primitives d'arrondi utilisees ici — ceilDiv,
 * demiSup — sont TOUJOURS celles de Pilotage\Services\CalculCascade, jamais
 * reimplementees.
 *
 * 'part' et 'ticket_moyen' de chaque LigneCascade sont RECOPIES de
 * pilotage.hypothese_ligne (ET-P04 : toute valeur affichee doit s'expliquer
 * par ses composants) : cascade_calculee ne les porte pas.
 *
 * $resource EST UN TABLEAU ASSOCIATIF (et non un modele) :
 *   jeu: JeuHypotheses, lignes: Collection<CascadeCalculee>,
 *   total: CascadeCalculee, hypotheses: Collection<int, HypotheseLigne>
 *   (indexee par ligne_offre_id), repartitionCommercial: Collection<RepartitionCommercial>.
 * L'acces se fait par $this->resource[...] et non par propriete magique :
 * DelegatesToResource::__get() fait `$this->resource->{$key}`, qui echoue
 * sur un tableau (« Attempt to read property on array »).
 */
class CascadeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var JeuHypotheses $jeu */
        $jeu = $this->resource['jeu'];
        /** @var Collection<int, CascadeCalculee> $lignesCascade */
        $lignesCascade = $this->resource['lignes'];
        /** @var CascadeCalculee $totalCascade */
        $totalCascade = $this->resource['total'];
        /** @var Collection<int, HypotheseLigne> $hypotheses */
        $hypotheses = $this->resource['hypotheses'];
        /** @var Collection<int, RepartitionCommercial> $repartitionCommercial */
        $repartitionCommercial = $this->resource['repartitionCommercial'];

        $lignes = $lignesCascade
            ->map(static function (CascadeCalculee $ligne) use ($hypotheses): array {
                $hypothese = $hypotheses->get($ligne->ligne_offre_id);

                return [
                    'ligne_offre' => new LigneOffreResumeResource($ligne->ligneOffre),
                    'part' => $hypothese?->part,
                    'ticket_moyen' => $hypothese?->ticket_moyen,
                    'objectif_ligne' => $ligne->objectif_ligne,
                    'affaires' => $ligne->affaires,
                    'offres' => $ligne->offres,
                    'pipeline_requis' => $ligne->pipeline_requis,
                    'rdv_requis' => $ligne->rdv_requis,
                    'pistes_requises' => $ligne->pistes_requises,
                ];
            })
            ->values()
            ->all();

        $total = [
            'objectif_ligne' => $totalCascade->objectif_ligne,
            'affaires' => $totalCascade->affaires,
            'offres' => $totalCascade->offres,
            'pipeline_requis' => $totalCascade->pipeline_requis,
            'rdv_requis' => $totalCascade->rdv_requis,
            'pistes_requises' => $totalCascade->pistes_requises,
        ];

        return [
            'jeu' => new JeuHypothesesResource($jeu),
            'lignes' => $lignes,
            'total' => $total,
            'ecart_arrondi' => $this->ecartArrondi($jeu, $lignesCascade, $hypotheses),
            'par_commercial' => $this->parCommercial($total, $repartitionCommercial),
            'calcule_at' => $totalCascade->calcule_at->toJSON(),
        ];
    }

    /**
     * RG-P18, ADR-L6-03 — DERIVE A LA LECTURE : ca_implicite = Somme, sur
     * TOUTES les lignes, de affaires x ticket_moyen (recopie de
     * hypothese_ligne, jamais recalcule). Meme arithmetique que
     * CalculCascade::calculer(), REPRODUITE ICI EN ENTIERS parce que
     * cascade_calculee ne porte pas ticket_moyen : demiSup() reste l'UNIQUE
     * primitive appelee, jamais reimplementee.
     *
     * @param  Collection<int, CascadeCalculee>  $lignesCascade
     * @param  Collection<int, HypotheseLigne>  $hypotheses
     * @return array<string, mixed>
     */
    private function ecartArrondi(JeuHypotheses $jeu, Collection $lignesCascade, Collection $hypotheses): array
    {
        $caImplicite = 0;

        foreach ($lignesCascade as $ligne) {
            $hypothese = $hypotheses->get($ligne->ligne_offre_id);

            if ($hypothese !== null) {
                $caImplicite += $ligne->affaires * $hypothese->ticket_moyen;
            }
        }

        $objectifCa = $jeu->objectif_ca;
        $ecartAbsolu = $caImplicite - $objectifCa;

        // MEME FORMULE, DANS LE MEME ORDRE, QUE Pilotage\Services\CalculCascade::calculer()
        // (jamais recalculee autrement) : demiSup() applique DIRECTEMENT a
        // l'ecart signe, sans passer par une valeur absolue prealable.
        $ecartRatioE4 = $objectifCa === 0 ? 0 : CalculCascade::demiSup($ecartAbsolu * 10000, $objectifCa);
        $signe = $ecartRatioE4 < 0 ? '-' : '';

        return [
            'objectif_ca' => $objectifCa,
            'ca_implicite' => $caImplicite,
            'ecart_absolu' => $ecartAbsolu,
            'ecart_relatif' => $signe.sprintf('%d.%04d', intdiv(abs($ecartRatioE4), 10000), abs($ecartRatioE4) % 10000),
        ];
    }

    /**
     * EF-P7.8, ADR-L6-03 — DERIVE A LA LECTURE : cascade_calculee x
     * repartition_commercial.part. ARRONDIS, LES MEMES DEUX QU'AILLEURS :
     * objectif par DEMI SUPERIEUR (montant reparti), les quatre volumes par
     * SUPERIEUR STRICT (RG-P18). VIDE quand le jeu n'a aucune repartition
     * par commercial (EF-P6.4, priorite Should).
     *
     * @param  array<string, int>  $total
     * @param  Collection<int, RepartitionCommercial>  $repartitionCommercial
     * @return list<array<string, mixed>>
     */
    private function parCommercial(array $total, Collection $repartitionCommercial): array
    {
        return $repartitionCommercial
            ->map(static function (RepartitionCommercial $commercial) use ($total): array {
                $partE4 = CalculCascade::enDixMilliemes($commercial->part);

                return [
                    'utilisateur' => new UtilisateurResumeResource($commercial->utilisateur),
                    'part' => $commercial->part,
                    'objectif' => CalculCascade::demiSup($total['objectif_ligne'] * $partE4, 10000),
                    'affaires' => CalculCascade::ceilDiv($total['affaires'] * $partE4, 10000),
                    'offres' => CalculCascade::ceilDiv($total['offres'] * $partE4, 10000),
                    'pipeline_requis' => CalculCascade::ceilDiv($total['pipeline_requis'] * $partE4, 10000),
                    'rdv_requis' => CalculCascade::ceilDiv($total['rdv_requis'] * $partE4, 10000),
                    'pistes_requises' => CalculCascade::ceilDiv($total['pistes_requises'] * $partE4, 10000),
                ];
            })
            ->values()
            ->all();
    }
}
