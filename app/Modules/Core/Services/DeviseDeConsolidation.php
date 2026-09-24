<?php

namespace Modules\Core\Services;

use Illuminate\Support\Collection;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Filiale;

/**
 * ARCHI-L7-ADDENDUM, ADR-L7-10, ECART-L7-04 (CONFIRME SANS RESERVE) — UNIQUE
 * producteur du code 409 'devise_de_consolidation_heterogene'. Vit dans core
 * et est consomme par Modules\Suivi\Services\TableauDeBord ET par
 * Modules\Pilotage\Services\TableauDeBord : calculable a partir de core seul
 * (core.filiale, core.groupe), donc UN exemplaire, jamais deux copies
 * destinees a diverger (meme raisonnement qu'ARB-L7-10 pour
 * PerimetreDeConsolidation).
 *
 * LE CONTROLE PORTE SUR LE PERIMETRE EFFECTIF, c'est-a-dire APRES
 * intersection avec ?filiale_id : une filiale en devise etrangere qui n'
 * entre PAS dans le calcul ne doit jamais faire echouer une consolidation
 * par ailleurs homogene (precision ajoutee par l'addendum aux confirmations
 * d_ecarts).
 *
 * ADR-L0-06 TOUJOURS EN VIGUEUR : aucune conversion, aucune lecture de
 * core.taux_change (qui n'est meme pas migree). COUT REEL AUJOURD'HUI : NUL,
 * toutes les filiales du groupe etant en XOF.
 */
class DeviseDeConsolidation
{
    /**
     * @param  Collection<int, Filiale>  $filialesDuPerimetreEffectif
     */
    public function exigerPerimetreHomogene(Collection $filialesDuPerimetreEffectif, string $deviseConsolidation): void
    {
        $heterogenes = $filialesDuPerimetreEffectif
            ->filter(static fn (Filiale $filiale): bool => $filiale->devise !== $deviseConsolidation);

        if ($heterogenes->isEmpty()) {
            return;
        }

        $liste = $heterogenes
            ->map(static fn (Filiale $filiale): string => "{$filiale->raison_sociale} ({$filiale->devise})")
            ->implode(', ');

        throw new ConflitDonnees(
            'devise_de_consolidation_heterogene',
            "La consolidation ne peut pas sommer des devises differentes : {$liste}. Devise du groupe : {$deviseConsolidation}. Restreignez le perimetre par ?filiale_id."
        );
    }
}
