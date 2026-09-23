<?php

namespace Modules\Suivi\Http\Controllers\Concerns;

use Illuminate\Database\Eloquent\Collection;
use Modules\Core\Models\Devis;
use Modules\Suivi\Models\LigneDevis as LigneDevisModele;
use Modules\Suivi\Services\CalculDevis;

/**
 * API-L4 components.schemas.TotauxDevis — assemble le tableau de totaux
 * rendu a la fois par GET/PUT /suivi/devis/{id}/lignes (EnsembleLignesDevis)
 * et par POST /suivi/devis/{id}/version (DevisResume.totaux) : LES CINQ
 * COLONNES SONT CELLES STOCKEES SUR core.devis (jamais recalculees par une
 * lecture, ADR-L2-05), ventilation_tva est DERIVEE des lignes COURANTES
 * (aucune colonne ne la porte).
 *
 * Partagee entre LigneDevisController et VersionDevisController pour
 * qu'une seule methode construise cette forme (CLAUDE.md § « logique
 * metier dans les Services » : ceci reste une PROJECTION, pas une regle de
 * gestion — le calcul lui-meme vit dans CalculDevis).
 */
trait ConstruitTotauxDevis
{
    /**
     * @param  Collection<int, LigneDevisModele>  $lignes  DOIT porter la relation `article` chargee (with('article'))
     * @return array{total_ht: int, total_tva: int, total_ttc: int, total_recurrent_mensuel_ht: int, remise_globale: string, ventilation_tva: list<array{taux_tva: string, base_ht: int, montant_tva: int}>}
     */
    protected function totauxAvecVentilation(Devis $devis, Collection $lignes, CalculDevis $calculDevis): array
    {
        $pourVentilation = $lignes->map(static fn (LigneDevisModele $ligne): array => [
            'total_ht' => $ligne->total_ht,
            'taux_tva' => $ligne->taux_tva,
            'recurrent' => $ligne->article_id !== null && (bool) $ligne->article?->recurrent,
            'periodicite' => $ligne->article?->periodicite,
        ])->all();

        $remiseGlobale = (string) $devis->remise_globale;

        return [
            'total_ht' => $devis->total_ht,
            'total_tva' => $devis->total_tva,
            'total_ttc' => $devis->total_ttc,
            'total_recurrent_mensuel_ht' => $devis->total_recurrent_mensuel_ht,
            'remise_globale' => $remiseGlobale,
            'ventilation_tva' => $calculDevis->calculerVentilationTva($pourVentilation, $remiseGlobale),
        ];
    }

    /**
     * @return Collection<int, LigneDevisModele>
     */
    protected function lignesTrieesAvecArticle(Devis $devis): Collection
    {
        return LigneDevisModele::query()
            ->where('devis_id', $devis->getKey())
            ->with('article')
            ->orderBy('ordre')
            ->orderBy('id')
            ->get();
    }
}
