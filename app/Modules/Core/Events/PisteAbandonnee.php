<?php

namespace Modules\Core\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Modules\Core\Events\Contracts\SortieDePiste;

/**
 * ARCHI-L2 § ADR-L2-01 point (3.e) — emis par Core\Services\
 * TransitionStatutPiste apres commit du passage au statut 'abandonnee'.
 * Ecouteur pilotage SortirDuPipeline (RG-P09, L5), enregistre sur
 * l'interface Modules\Core\Events\Contracts\SortieDePiste (commune avec
 * PistePerdue).
 *
 * motifId est NULLABLE : l'abandon peut n'en porter aucun (contrairement a
 * la perte, ou Core\Services\TransitionStatutPiste l'exige).
 */
final class PisteAbandonnee implements ShouldDispatchAfterCommit, SortieDePiste
{
    public function __construct(
        public readonly int $pisteId,
        public readonly int $filialeId,
        public readonly ?int $motifId,
        public readonly string $sortieLe,
        public readonly ?int $declencheurUtilisateurId,
    ) {}

    public function pisteId(): int
    {
        return $this->pisteId;
    }

    public function filialeId(): int
    {
        return $this->filialeId;
    }

    public function motifId(): ?int
    {
        return $this->motifId;
    }

    public function sortieLe(): string
    {
        return $this->sortieLe;
    }

    public function declencheurUtilisateurId(): ?int
    {
        return $this->declencheurUtilisateurId;
    }
}
