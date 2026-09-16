<?php

namespace Modules\Core\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * ARCHI-L2 § ADR-L2-01 point (3.a) — emis par Core\Services\
 * TransitionStatutPiste APRES COMMIT du passage qualification -> en_cours,
 * une seule fois par piste. Ecouteur pilotage OuvrirEntreePipeline (RG-P03,
 * L5).
 *
 * CHARGE UTILE SCALAIRE UNIQUEMENT (ADR-L2-01 point 2) : aucun modele
 * Eloquent, aucune collection, aucun Carbon — l'ecouteur s'execute sans
 * utilisateur authentifie, donc sans Global Scope utilisable ; ce que
 * l'ecouteur relit, il le relit explicitement et sous sa propre
 * responsabilite. tiers_id est AJOUTE au-dela du tableau de
 * docs/architecture.md : sans lui, l'ecouteur relirait core.piste pour un
 * seul champ.
 */
final class PisteQualifiee implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly int $pisteId,
        public readonly int $filialeId,
        public readonly int $tiersId,
        public readonly string $qualifieeLe,
        public readonly ?int $declencheurUtilisateurId,
    ) {}
}
