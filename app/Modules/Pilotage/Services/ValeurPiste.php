<?php

namespace Modules\Pilotage\Services;

use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Models\Devis;
use Modules\Pilotage\Models\EntreePipeline;

/**
 * RG-P11, RG-P13 — docs/calculs.md § 2, ADR-L5-08. Montant estime tant
 * qu'aucune offre n'est emise ; des qu'un devis est emis, total HT du devis
 * ACTIF (statut 'emis' ou 'accepte', version la plus haute).
 *
 * CORRECTION DU 14/09/2026 (ADR-L0-05) : l'ancienne formule soustrayait un
 * « mois_deja_comptes » qui n'etait defini nulle part, alors que total_ht
 * est deja la somme des SEULES lignes ponctuelles (§ 9). Les deux termes
 * s'ADDITIONNENT, sans exception, JAMAIS de soustraction :
 *   valeur = total_ht (lignes ponctuelles) + recurrent_mensuel_ht x duree_comptabilisation
 *
 * `piste.budget_alloue` N'EST JAMAIS une valeur de pipeline (RG-P11).
 * N'ECRIT JAMAIS entree_pipeline.montant_estime.
 */
final class ValeurPiste
{
    /** @var array<int, int> cache local des durees, une lecture par filiale */
    private array $dureesParFiliale = [];

    public function __construct(private readonly ResolveurParametreFiliale $parametres) {}

    /**
     * RG-P11 — forme unitaire. Delegue a la forme groupee pour n'avoir
     * qu'une seule implementation de la regle.
     */
    public function pourPiste(int $pisteId): int
    {
        return $this->pourPistes([$pisteId])[$pisteId] ?? 0;
    }

    /**
     * RG-P11, RG-P13, ADR-L5-08 — forme groupee, ANTI N+1 : charge en un
     * nombre constant de requetes les devis actifs et les entrees au
     * pipeline des pistes demandees.
     *
     * @param  list<int>  $pisteIds
     * @return array<int, int>
     */
    public function pourPistes(array $pisteIds): array
    {
        if ($pisteIds === []) {
            return [];
        }

        $devisActifsParPiste = Devis::query()
            ->whereIn('piste_id', $pisteIds)
            ->whereIn('statut', ['emis', 'accepte'])
            ->orderByDesc('version')
            ->get()
            ->groupBy('piste_id')
            ->map(static fn ($devis) => $devis->first());

        $entrees = EntreePipeline::query()
            ->whereIn('piste_id', $pisteIds)
            ->get()
            ->keyBy('piste_id');

        $resultat = [];

        foreach ($pisteIds as $pisteId) {
            $devisActif = $devisActifsParPiste->get($pisteId);

            if ($devisActif !== null) {
                $resultat[$pisteId] = $this->valeurDuDevis($devisActif);

                continue;
            }

            // Aucun devis emis ou accepte : montant estime a l'entree au
            // pipeline. Aucune entree (piste hors pipeline) -> 0, jamais une
            // soustraction ni piste.budget_alloue (RG-P11).
            $entree = $entrees->get($pisteId);
            $resultat[$pisteId] = $entree === null ? 0 : $entree->montant_estime;
        }

        return $resultat;
    }

    /**
     * docs/calculs.md § 2 : ponctuel (total_ht, lignes ponctuelles) +
     * recurrent (recurrent_mensuel_ht x duree_comptabilisation). AUCUNE
     * SOUSTRACTION.
     */
    private function valeurDuDevis(Devis $devis): int
    {
        $duree = $this->dureesParFiliale[$devis->filiale_id]
            ??= $this->parametres->dureeComptabilisationMois($devis->filiale_id);

        return $devis->total_ht + ($devis->total_recurrent_mensuel_ht * $duree);
    }
}
