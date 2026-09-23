<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L4 components.schemas.TotauxDevis — projection d'un TABLEAU deja
 * assemble par le controleur (Modules\Suivi\Http\Controllers\Concerns\
 * ConstruitTotauxDevis), et non d'un modele Eloquent : les cinq colonnes
 * proviennent de core.devis (STOCKEES, RECALCULEES uniquement au PUT — RG-34,
 * ADR-L2-05) ; ventilation_tva N'EST PAS PERSISTEE (aucune colonne au
 * dictionnaire) et est DERIVEE a chaque lecture depuis les lignes courantes
 * par Modules\Suivi\Services\CalculDevis::calculerVentilationTva(), avec LA
 * MEME arithmetique que les totaux stockes — ce n'est pas un recalcul des
 * totaux eux-memes, seulement l'expression du detail par taux qui les
 * justifie.
 *
 * RAPPEL (API-L4) : total_ht N'EST PAS la somme des total_ht des lignes des
 * que remise_globale > 0 — ce n'est pas une incoherence, c'est RG-34.
 *
 * @property array{total_ht: int, total_tva: int, total_ttc: int, total_recurrent_mensuel_ht: int, remise_globale: string, ventilation_tva: list<array{taux_tva: string, base_ht: int, montant_tva: int}>} $resource
 */
class TotauxDevisResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'total_ht' => $this->resource['total_ht'],
            'total_tva' => $this->resource['total_tva'],
            'total_ttc' => $this->resource['total_ttc'],
            'total_recurrent_mensuel_ht' => $this->resource['total_recurrent_mensuel_ht'],
            'remise_globale' => $this->resource['remise_globale'],
            'ventilation_tva' => $this->resource['ventilation_tva'],
        ];
    }
}
