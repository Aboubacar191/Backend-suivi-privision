<?php

namespace Modules\Core\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * ARCHI-L2 § ADR-L2-01 point (3.b) — emis par Core\Services\
 * EnregistrementActivite apres commit de la CREATION, ET apres commit d'un
 * CORRECTIF (le correctif est une activite : il vaut enregistrement).
 * Ecouteur pilotage EvaluerRdvQualifie (RG-P12, L5).
 *
 * pisteId est NULLABLE (core.activite.piste_id nullable : prospection amont
 * sans piste, EF-5.7) — l'ecouteur DOIT traiter le cas null en ne faisant
 * rien, sans lever. core NE RESOUT PAS compte_rdv : il transporte
 * typeActiviteId, c'est pilotage qui lit core.type_activite.compte_rdv
 * (RG-P12). Si core resolvait la regle, il porterait une regle de pilotage.
 */
final class ActiviteEnregistree implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly int $activiteId,
        public readonly int $filialeId,
        public readonly ?int $pisteId,
        public readonly int $tiersId,
        public readonly int $typeActiviteId,
        public readonly string $dateHeure,
        public readonly ?int $declencheurUtilisateurId,
    ) {}
}
