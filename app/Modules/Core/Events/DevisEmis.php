<?php

namespace Modules\Core\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * ARCHI-L2 § ADR-L2-01 point (3.c) — emis par Core\Services\EmissionDevis
 * apres commit de POST /devis/{id}/emettre. Ecouteur pilotage MajValeurPiste
 * (RG-P11, L5).
 *
 * montantHt est un ENTIER FCFA (CLAUDE.md regle 6) et vaut core.devis.total_ht
 * AU MOMENT DE L'EMISSION — pas une valeur recalculee a la consommation :
 * RG-P11 remplace le montant ESTIME par le montant du devis EMIS, un fait
 * date. devise voyage bien que le systeme soit mono-devise (ADR-L0-06) : un
 * ecouteur qui suppose XOF sans le lire sera faux le jour ou cette dette sera
 * levee, et rien ne le signalera.
 */
final class DevisEmis implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly int $devisId,
        public readonly int $filialeId,
        public readonly int $pisteId,
        public readonly int $montantHt,
        public readonly string $devise,
        public readonly string $emisLe,
        public readonly ?int $declencheurUtilisateurId,
    ) {}
}
