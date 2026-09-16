<?php

namespace Modules\Core\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * ARCHI-L2 § ADR-L2-01 point (3.f) — DECLARE dans core (le DECLARANT n'est
 * pas l'EMETTEUR), EMIS PAR suivi (L3, hors perimetre de cette mission),
 * CONSOMME PAR pilotage (MajCritereSpectre, RG-P06, L5). core ne l'emet
 * JAMAIS lui-meme : le loger ailleurs que dans core obligerait pilotage a
 * referencer Modules\Suivi, violation directe de la regle 1 de CLAUDE.md.
 *
 * couverture est une CHAINE DECIMALE a quatre decimales ('0.7100'), JAMAIS un
 * float PHP : elle alimente une valeur decimal(5,4) dans [0,1] et CLAUDE.md
 * regle 6 interdit le flottant — sur une probabilite multipliee par un
 * montant, une derive de representation devient un ecart de CA.
 *
 * declencheurUtilisateurId n'est PAS obligatoire ici : le spectre est
 * RECALCULE par un service, pas saisi. Il reste dans la charge, nullable,
 * pour l'audit.
 */
final class SpectreMisAJour implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly int $pisteId,
        public readonly int $filialeId,
        public readonly string $couverture,
        public readonly string $calculeLe,
        public readonly ?int $declencheurUtilisateurId = null,
    ) {}
}
