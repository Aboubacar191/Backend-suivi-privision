<?php

namespace Modules\Core\Services\Resultats;

/**
 * ARCHI-L2 § ADR-L2-03 point (2) — Core\Services\DetectionDoublonTiers rend
 * une LISTE de candidats, elle ne decide pas. `critere` vaut 'nom' (index
 * unique fonctionnel, JAMAIS confirmable) ou 'rccm' (index simple,
 * confirmable par confirmer_doublon=true).
 */
final class CandidatDoublonTiers
{
    public function __construct(
        public readonly int $id,
        public readonly string $raisonSociale,
        public readonly ?string $rccm,
        public readonly string $statut,
        public readonly string $critere,
    ) {}
}
