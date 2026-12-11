<?php

namespace Modules\Core\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * ARCHI-L2 § ADR-L2-01 point (3.d) — emis par Core\Services\ReponseDevis
 * apres commit de POST /devis/{id}/reponse avec reponse='accepte'. Ecouteur
 * pilotage EnregistrerCaSigne (RG-P15, L5).
 *
 * accepteLe est la DATE D'ACCEPTATION SAISIE (core_devis.date_acceptation),
 * JAMAIS la date de traitement : RG-P15 impute le CA signe AU MOIS
 * D'ACCEPTATION, et un rejeu (tries jusqu'a 5, backoff) ne doit pas changer
 * le mois d'imputation — c'est exactement ce que le transport de la date,
 * plutot que son calcul cote ecouteur, garantit.
 */
final class DevisAccepte implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly int $devisId,
        public readonly int $filialeId,
        public readonly int $pisteId,
        public readonly int $montantHt,
        public readonly string $devise,
        public readonly string $accepteLe,
        public readonly ?int $declencheurUtilisateurId,
    ) {}
}
